<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Workbench\Http;

use Frootbox\Workbench\Check\CheckResults;
use Frootbox\Workbench\Project\Project;
use Frootbox\Workbench\Workbench;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * The own pages of the workbench: the start page with all projects, the
 * notice about open migrations and errors. Plain HTML with its CSS inside,
 * light and dark (decision 0254).
 */
final readonly class Pages
{
    public function __construct(private Workbench $workbench) {}

    /**
     * @param string $origin E.g. "http://" and ":8300" around the host, as "http://%s:8300"
     * @param bool   $local  The request comes from this computer: buttons to sign in (decision 0329)
     */
    public function start(string $origin, bool $local = false): ResponseInterface
    {
        $results = new CheckResults($this->workbench->config)->all();
        $projects = $this->workbench->projects;
        $groups = '';

        foreach (self::byVendor($projects->all()) as $vendor => $members) {
            $rows = '';

            foreach ($members as $project) {
                $url = \sprintf($origin, $projects->host($project));
                $badges = $this->badges($project, $results[$project->name] ?? null);
                $long = $projects->unique($project) ? \sprintf('<br><span class="muted">also <a href="%s">%s</a></span>', self::e(\sprintf($origin, $project->name . '.' . $this->workbench->config->domain)), self::e($project->name)) : '';
                $theme = $this->theme($project);
                $rows .= \sprintf(
                    '<tr data-search="%s" data-url="%s"><th scope="row"><a href="%s">%s</a>%s</th><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td></tr>',
                    self::e(mb_strtolower(implode(' ', [$projects->host($project), $project->name, $project->folder(), $theme]))),
                    self::e($url),
                    self::e($url),
                    self::e($projects->host($project)),
                    $long,
                    self::e($project->folder()),
                    self::e($theme),
                    $badges,
                    $local && $project->installed() ? self::signIn($project) : '',
                );
            }

            $groups .= \sprintf(
                '<tbody data-vendor="%s"><tr class="group"><th colspan="5" scope="rowgroup"><button type="button" class="toggle" aria-expanded="true">%s <span class="muted">%d</span></button></th></tr>%s</tbody>',
                self::e($vendor),
                self::e($vendor),
                \count($members),
                $rows,
            );
        }

        $hints = $this->hints();
        $body = '' === $groups
            ? '<p>No projects yet. Create one with <code>bin/workbench new Vendor/Site</code>.</p>'
            : '<div class="search" hidden><label for="quicksearch" class="visually-hidden">Search projects</label><input type="search" id="quicksearch" placeholder="Search address, folder or theme  ( / )" autocomplete="off"><span class="muted" id="found" aria-live="polite"></span></div>'
                . '<table><thead><tr><th scope="col">Address</th><th scope="col">Folder</th><th scope="col">Theme</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Backend</span></th></tr></thead>' . $groups . '</table>'
                . '<p class="muted" id="nothing" hidden>No project matches.</p>'
                . self::script();

        return self::page(200, 'Workbench', \sprintf(
            '<h1>Workbench</h1><p class="muted">%d projects in <code>%s</code>. Check all with <code>bin/workbench check</code>.</p>%s%s',
            \count($projects->all()),
            self::e($this->workbench->config->root),
            $hints,
            $body,
        ));
    }

    /**
     * The projects by vendor, vendors and sites in alphabetical order,
     * the projects named in workbench.yaml last.
     *
     * @param array<string, Project> $projects
     *
     * @return array<string, list<Project>>
     */
    public static function byVendor(array $projects): array
    {
        $groups = [];
        $named = [];

        foreach ($projects as $project) {
            if (null === $project->vendor) {
                $named[] = $project;
            } else {
                $groups[$project->vendor][] = $project;
            }
        }

        uksort($groups, strnatcasecmp(...));
        $bySite = static fn(Project $a, Project $b): int => strnatcasecmp($a->site, $b->site);

        foreach ($groups as &$members) {
            usort($members, $bySite);
        }

        unset($members);

        if ([] !== $named) {
            usort($named, $bySite);
            $groups['Other'] = [...$groups['Other'] ?? [], ...$named];
        }

        return $groups;
    }

    public function migrations(Project $project, int $pending, bool $copies): ResponseInterface
    {
        $copy = $copies
            ? 'A backup of the database goes to <code>storage/backups/</code> first.'
            : 'There is no database to back up, so <strong>no backup</strong> is made.';

        return self::page(503, 'Migrations open · ' . $project->title(), \sprintf(
            '<h1>%s</h1><p>The current core brings <strong>%d %s</strong> this database has not run yet. %s</p>'
            . '<form method="post" action="/_workbench/migrate"><button type="submit">Migrate now</button></form>'
            . '<p class="muted">Or on the console: <code>bin/workbench migrate %s</code></p>',
            self::e($project->title()),
            $pending,
            1 === $pending ? 'migration' : 'migrations',
            $copy,
            self::e($project->name),
        ));
    }

    /**
     * @param list<string> $items
     */
    public function problem(int $status, string $title, string $message, array $items = []): ResponseInterface
    {
        $list = [] === $items ? '' : '<ul>' . implode('', array_map(static fn(string $item): string => '<li><code>' . self::e($item) . '</code></li>', $items)) . '</ul>';

        return self::page($status, $title, \sprintf('<h1>%s</h1><p>%s</p>%s', self::e($title), $message, $list));
    }

    public static function e(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array{ok: bool, checkedAt: string, pages: int, pending: int, problems: list<string>}|null $result
     */
    private function badges(Project $project, ?array $result): string
    {
        $badges = [];

        if (!$project->installed()) {
            $badges[] = self::badge('warning', 'Not set up', 'Run: bin/workbench run ' . $project->name . ' install');
        }

        try {
            $missing = $this->workbench->source($project)->missing();
        } catch (Throwable $error) {
            $missing = [$error->getMessage()];
        }

        if ([] !== $missing) {
            $badges[] = self::badge('error', 'Packages missing', implode(', ', $missing));
        }

        if (!$this->workbench->projects->unique($project)) {
            $badges[] = self::badge('neutral', 'Short name taken', 'Another project is also called ' . $project->short);
        }

        if (null !== $result) {
            $when = substr($result['checkedAt'], 0, 16);
            $badges[] = $result['ok']
                ? self::badge('success', 'Checked', \sprintf('%d pages fine, %s', $result['pages'], $when))
                : self::badge('error', 'Check failed', implode("\n", $result['problems']) . "\n" . $when);
        }

        return implode(' ', $badges);
    }

    private function theme(Project $project): string
    {
        try {
            $config = Yaml::parseFile($project->path . '/config/app.yaml');
        } catch (Throwable) {
            return '';
        }

        $theme = \is_array($config) ? ($config['theme'] ?? null) : null;

        return \is_string($theme) ? $theme : 'frootbox/theme-base';
    }

    /**
     * Notes about the workbench itself.
     */
    private function hints(): string
    {
        $central = $this->workbench->central;
        $updated = $central->updatedAt();

        if (null === $updated) {
            return '<p class="note">The workbench has no <code>vendor/</code> yet. Run <code>composer install</code> in its folder.</p>';
        }

        $files = [
            ...self::glob($this->workbench->config->monorepo . '/packages/*/composer.json'),
            ...self::glob($this->workbench->config->monorepo . '/packages/*/*/composer.json'),
        ];
        $newer = array_filter($files, static fn(string $file): bool => (int) filemtime($file) > $updated);

        return [] === $newer ? '' : '<p class="note">A package of the monorepo changed its dependencies. Run <code>vendor/bin/workbench update</code>.</p>';
    }

    /**
     * @return list<string>
     */
    private static function glob(string $pattern): array
    {
        $files = glob($pattern);

        return false === $files ? [] : $files;
    }

    private static function signIn(Project $project): string
    {
        return \sprintf(
            '<form method="post" action="/_workbench/sign-in"><input type="hidden" name="project" value="%s"><button type="submit" class="small" aria-label="Sign in to %s">Sign in</button></form>',
            self::e($project->name),
            self::e($project->title()),
        );
    }

    /**
     * Quick search and folding of vendors; the folded vendors stay folded
     * in this browser.
     */
    private static function script(): string
    {
        return <<<'HTML'
            <script>
            (() => {
                const key = 'workbench.folded';
                const folded = new Set(JSON.parse(localStorage.getItem(key) || '[]'));
                const groups = [...document.querySelectorAll('tbody[data-vendor]')];
                const box = document.querySelector('.search');
                const input = document.getElementById('quicksearch');
                const found = document.getElementById('found');
                const nothing = document.getElementById('nothing');
                const table = document.querySelector('table');
                const save = () => localStorage.setItem(key, JSON.stringify([...folded]));

                const update = () => {
                    const terms = input.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
                    let shown = 0;
                    for (const group of groups) {
                        const open = terms.length > 0 || !folded.has(group.dataset.vendor);
                        group.querySelector('.toggle').setAttribute('aria-expanded', String(open));
                        let matches = 0;
                        for (const row of group.querySelectorAll('tr[data-search]')) {
                            const match = terms.every((term) => (group.dataset.vendor.toLowerCase() + ' ' + row.dataset.search).includes(term));
                            row.hidden = !open || !match;
                            matches += match ? 1 : 0;
                        }
                        group.hidden = matches === 0;
                        shown += matches;
                    }
                    found.textContent = terms.length > 0 ? shown + (shown === 1 ? ' project' : ' projects') : '';
                    nothing.hidden = shown > 0;
                    table.hidden = shown === 0;
                };

                for (const group of groups) {
                    group.querySelector('.toggle').addEventListener('click', () => {
                        if (input.value.trim() !== '') {
                            return;
                        }
                        const vendor = group.dataset.vendor;
                        folded.has(vendor) ? folded.delete(vendor) : folded.add(vendor);
                        save();
                        update();
                    });
                }

                input.addEventListener('input', update);
                input.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape') {
                        input.value = '';
                        update();
                    }
                    if (event.key === 'Enter') {
                        const rows = document.querySelectorAll('tr[data-search]:not([hidden])');
                        if (rows.length === 1) {
                            location.href = rows[0].dataset.url;
                        }
                    }
                });
                document.addEventListener('keydown', (event) => {
                    if (event.key === '/' && document.activeElement !== input && !event.metaKey && !event.ctrlKey) {
                        event.preventDefault();
                        input.focus();
                    }
                });

                box.hidden = false;
                input.focus();
                update();
            })();
            </script>
            HTML;
    }

    private static function badge(string $tone, string $label, string $detail): string
    {
        return \sprintf('<span class="badge badge--%s" title="%s">%s</span>', $tone, self::e($detail), self::e($label));
    }

    public static function page(int $status, string $title, string $content): ResponseInterface
    {
        $title = self::e($title);
        $html = <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex">
            <title>{$title}</title>
            <style>
            :root { color-scheme: light dark; --bg: #f6f7f9; --surface: #fff; --text: #13202b; --muted: #556270; --line: #dde2e8; --link: #6b21d9; --accent: #7c3aed; --accent-text: #fff;
                --success: #146c43; --success-bg: #e3f4ea; --warning: #8a5300; --warning-bg: #fdf1dc; --error: #b42318; --error-bg: #fde8e7; --neutral-bg: #eceff3; }
            @media (prefers-color-scheme: dark) { :root { --bg: #11161c; --surface: #1a2129; --text: #e8edf2; --muted: #a2adb9; --line: #2e3843; --link: #c4a6ff; --accent: #8b5cf6;
                --success: #8fd9b0; --success-bg: #173426; --warning: #f6c56b; --warning-bg: #3a2a0f; --error: #ffaaa3; --error-bg: #3d1714; --neutral-bg: #26303a; } }
            * { box-sizing: border-box; }
            body { margin: 0; padding: 2rem 1rem; background: var(--bg); color: var(--text); font: 15px/1.5 system-ui, sans-serif; }
            main { max-inline-size: 72rem; margin-inline: auto; }
            h1 { margin: 0 0 .25rem; font-size: 1.75rem; }
            a { color: var(--link); }
            code { font: .875em ui-monospace, monospace; }
            .muted { color: var(--muted); }
            .note { padding: .75rem 1rem; border-radius: .5rem; background: var(--warning-bg); color: var(--warning); }
            table { inline-size: 100%; border-collapse: collapse; background: var(--surface); border: 1px solid var(--line); border-radius: .5rem; overflow: hidden; }
            th, td { padding: .6rem .8rem; border-block-end: 1px solid var(--line); text-align: start; vertical-align: top; }
            thead th { font-size: .8rem; color: var(--muted); }
            tbody th { font-weight: 600; }
            .badge { display: inline-block; margin: 0 .25rem .25rem 0; padding: .1rem .5rem; border-radius: 1rem; font-size: .8rem; font-weight: 600; background: var(--neutral-bg); }
            .badge--success { background: var(--success-bg); color: var(--success); }
            .badge--warning { background: var(--warning-bg); color: var(--warning); }
            .badge--error { background: var(--error-bg); color: var(--error); }
            button { padding: .6rem 1.1rem; border: 0; border-radius: .5rem; background: var(--accent); color: var(--accent-text); font: inherit; font-weight: 600; cursor: pointer; }
            th, td { overflow-wrap: anywhere; }
            button.small { padding: .3rem .8rem; font-size: .85rem; white-space: nowrap; }
            form { margin: 0; }
            .search { display: flex; align-items: center; gap: .75rem; margin-block-end: 1rem; }
            .search input { flex: 1; max-inline-size: 28rem; padding: .55rem .8rem; border: 1px solid var(--line); border-radius: .5rem; background: var(--surface); color: var(--text); font: inherit; }
            .search input:focus-visible { outline: 3px solid var(--link); outline-offset: 1px; }
            tr.group th { padding: 0; background: var(--neutral-bg); }
            .toggle { display: flex; gap: .5rem; align-items: center; inline-size: 100%; padding: .5rem .8rem; border-radius: 0; background: transparent; color: var(--text); text-align: start; }
            .toggle::before { content: ""; inline-size: .45rem; block-size: .45rem; border-inline-end: 2px solid currentColor; border-block-end: 2px solid currentColor; transform: rotate(45deg); transition: transform .15s; }
            .toggle[aria-expanded="false"]::before { transform: rotate(-45deg); }
            .toggle .muted { font-weight: 400; }
            [hidden] { display: none !important; }
            .visually-hidden { position: absolute; inline-size: 1px; block-size: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
            button:focus-visible, a:focus-visible { outline: 3px solid var(--link); outline-offset: 2px; }
            @media (max-width: 40rem) { table, thead, tbody, tr, th, td { display: block; } thead { display: none; } tr { border-block-end: 1px solid var(--line); } th, td { border: 0; padding-block: .25rem; } }
            </style>
            </head>
            <body><main>{$content}</main></body>
            </html>
            HTML;

        return new Response($status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'], $html);
    }
}
