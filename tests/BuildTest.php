<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Workbench\Tests;

use Frootbox\Workbench\Build\Builder;
use Frootbox\Workbench\Project\Project;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Dotenv\Dotenv;

#[CoversClass(Builder::class)]
final class BuildTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = Folder::create();
    }

    protected function tearDown(): void
    {
        Folder::remove($this->folder);
    }

    public function testComposerCopiesThePackagesForTheBuild(): void
    {
        $composer = Builder::composerForBuild([
            'name' => 'acme/site',
            'repositories' => [
                ['type' => 'path', 'url' => '../../../frootbox2/packages/modules/*', 'options' => ['symlink' => true]],
                ['type' => 'path', 'url' => 'extensions/*'],
                ['type' => 'path', 'url' => '/opt/packages/*'],
                ['type' => 'composer', 'url' => 'https://repo.example.org'],
            ],
            'require' => ['frootbox/core' => '^0.1@dev'],
            'require-dev' => ['frootbox/migrate-frootbox1' => '^0.1@dev'],
            'autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests/']],
        ], '/Users/me/Sites/frootbox-sites/Acme/Site');

        self::assertSame([
            ['type' => 'path', 'url' => '/Users/me/Sites/frootbox2/packages/modules/*', 'options' => ['symlink' => false]],
            ['type' => 'path', 'url' => 'extensions/*', 'options' => ['symlink' => false]],
            ['type' => 'path', 'url' => '/opt/packages/*', 'options' => ['symlink' => false]],
            ['type' => 'composer', 'url' => 'https://repo.example.org'],
        ], $composer['repositories'], 'Outside the project absolute, inside it relative, so Composer remembers extensions/.');
        self::assertSame(['frootbox/core' => '^0.1@dev'], $composer['require']);
        self::assertArrayNotHasKey('require-dev', $composer, 'The import of Frootbox 1 stays home.');
        self::assertArrayNotHasKey('autoload-dev', $composer);
    }

    public function testCopiesTheProjectWithoutWhatStaysHome(): void
    {
        $project = $this->folder . '/Acme/Site';

        foreach (['composer.json', 'composer.lock', '.env', '.env.example', 'config/app.yaml', 'bin/frootbox', 'public/index.php', 'public/.htaccess', 'public/assets/acme/site.css', 'public/media/1/a.jpg', 'storage/database.sqlite', 'storage/media/a.jpg', 'storage/backups/old.sqlite.gz', 'vendor/autoload.php', 'var/log/dev.log', 'migration/mapping.yaml', 'design/home.pdf', 'extensions/acme-site/frootbox.yaml', 'extensions/acme-site/node_modules/x/index.js', '.git/HEAD'] as $file) {
            Folder::write($project . '/' . $file, $file);
        }

        Builder::copy($project, $this->folder . '/code', withContent: false);
        Builder::copy($project, $this->folder . '/content', withContent: true);

        self::assertSame(['.env.example', 'bin/frootbox', 'composer.json', 'config/app.yaml', 'extensions/acme-site/frootbox.yaml', 'public/.htaccess', 'public/index.php'], self::files($this->folder . '/code'));
        self::assertSame(['.env.example', 'bin/frootbox', 'composer.json', 'config/app.yaml', 'extensions/acme-site/frootbox.yaml', 'public/.htaccess', 'public/index.php', 'public/media/1/a.jpg', 'storage/database.sqlite', 'storage/media/a.jpg'], self::files($this->folder . '/content'), 'The content only on request, never the backups.');
    }

    public function testWarnsWithoutTheAddressOfTheWebsite(): void
    {
        Folder::write($this->folder . '/config/app.yaml', "app:\n  name: Acme\n");
        self::assertStringContainsString('no app.url', Builder::warnings($this->folder)[0] ?? '');

        Folder::write($this->folder . '/config/app.yaml', "app:\n  name: Acme\n  url: https://www.example.org\n");
        self::assertSame([], Builder::warnings($this->folder));
    }

    public function testAVariableTheConfigurationReadsComesAlongAndIsAskedForOnTheServer(): void
    {
        $project = $this->folder . '/Acme/Site';
        Folder::project($project);
        Folder::write($project . '/config/app.yaml', "app:\n  url: '%env(APP_URL)%'\ndatabase:\n  url: '%env(DATABASE_URL)%'\n# nl: { domain: '%env(DOMAIN_NL)%' }\n");
        Folder::write($project . '/config/extensions/acme/shop.yaml', "key: '%env(SHOP_KEY)%'\n");
        Folder::write($project . '/.env', "APP_SECRET=s3cret\nAPP_URL=\nSHOP_KEY='lo\"cal \$x'\nMAILER_DSN=smtp://localhost\n");
        $environments = [];
        $builder = new Builder(static fn(): int => 0, static function (string $folder, array $arguments, array $environment) use (&$environments): int {
            // As the console reads it: the process, then .env, since an empty variable never reaches a process.
            $file = $folder . '/.env';
            $environments[] = [...(is_file($file) ? new Dotenv()->parse((string) file_get_contents($file)) : []), ...array_filter($environment, static fn(string $value): bool => '' !== $value)];

            return 0;
        }, static function (): void {});

        $build = $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds');

        self::assertSame(['APP_URL', 'DATABASE_URL', 'SHOP_KEY'], Builder::configVariables($project));
        self::assertSame('', $environments[0]['APP_URL'] ?? null, 'Publishing needs every variable the configuration reads.');
        self::assertSame('lo"cal $x', $environments[0]['SHOP_KEY'] ?? null);
        self::assertArrayNotHasKey('MAILER_DSN', $environments[0], 'Nothing else of the workbench.');
        self::assertSame('pdo-sqlite:///storage/database.sqlite', $environments[0]['DATABASE_URL']);

        self::assertFileDoesNotExist($build['folder'] . '/.env', 'Nothing of the workbench goes up.');
        $live = (string) file_get_contents($build['folder'] . '/.env.live');
        self::assertMatchesRegularExpression('/^APP_URL=$/m', $live);
        self::assertMatchesRegularExpression('/^SHOP_KEY=$/m', $live, 'The server gets its own value, never the one of the workbench.');
        self::assertStringContainsString('APP_URL, SHOP_KEY', implode("\n", $build['warnings']));
    }

    public function testRefusesASymlinkInTheProject(): void
    {
        $project = $this->folder . '/Site';
        Folder::write($project . '/config/app.yaml', 'app: {}');
        symlink($project . '/config', $project . '/linked');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is a symlink');

        Builder::copy($project, $this->folder . '/build', withContent: false);
    }

    public function testStopsWhenComposerFails(): void
    {
        $project = $this->folder . '/Acme/Site';
        Folder::project($project);
        $builder = new Builder(static fn(): int => 1, static fn(): int => 0, static function (): void {});

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Composer failed');

        $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds');
    }

    public function testLocksTheFolderOfTheWebsiteForAWrongDocumentRoot(): void
    {
        $builder = new Builder(static fn(): int => 0, static fn(): int => 0, static function (): void {});
        $project = $this->folder . '/Acme/Site';
        Folder::project($project);
        Folder::write($project . '/public/.htaccess', "# own rules\n");

        $build = $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds');

        self::assertSame(Builder::GUARD, file_get_contents($build['folder'] . '/.htaccess'), 'Nothing outside public/ is served, not .env, not the database (decision 0270).');
        self::assertStringContainsString('must give 403 or 404', (string) file_get_contents($build['folder'] . '/DEPLOY.md'));
        self::assertSame(Builder::GUARD, file_get_contents(\dirname(__DIR__, 4) . '/skeleton/.htaccess'), 'New projects have the same.');

        // Apache reads the lock above for public/ too, public/ opens itself again (decision 0381).
        self::assertSame(Builder::GRANT . "# own rules\n", file_get_contents($build['folder'] . '/public/.htaccess'));
        self::assertStringStartsWith(Builder::GRANT, (string) file_get_contents(\dirname(__DIR__, 4) . '/skeleton/public/.htaccess'), 'New projects have it already.');

        // A project with one of its own keeps it.
        Folder::write($project . '/.htaccess', "Require all denied\n");
        $build = $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds', now: new \DateTimeImmutable('2026-01-01'));
        self::assertSame("Require all denied\n", file_get_contents($build['folder'] . '/.htaccess'));
    }

    public function testACopyWithContentLeavesTheConnectionToTheHubOut(): void
    {
        $project = $this->folder . '/Acme/Site';
        Folder::project($project);
        $calls = [];
        $builder = new Builder(static fn(): int => 0, static function (string $folder, array $arguments) use (&$calls): int {
            $calls[] = $arguments;

            return 0;
        }, static function (): void {});

        $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds');
        self::assertNotContains(['hub:disconnect', '--local', '--forget-key'], $calls, 'Without content there is no connection.');

        $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds', withContent: true, now: new \DateTimeImmutable('2026-01-01'));
        self::assertNotContains(['hub:disconnect', '--local', '--forget-key'], $calls, 'Nor without the database in storage/, e.g. with MySQL.');

        Folder::write($project . '/storage/database.sqlite', '');
        $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds', withContent: true, now: new \DateTimeImmutable('2026-01-02'));
        self::assertContains(['hub:disconnect', '--local', '--forget-key'], $calls, 'Two installations never share the key of the website.');
        self::assertContains(['sessions:end'], $calls, 'Nor sessions of users and visitors.');
        self::assertContains(['media:prune', '--unknown'], $calls, 'Nor the originals of earlier installs.');
    }

    public function testLeavesOutTheBackupMadeWhileBuilding(): void
    {
        $project = $this->folder . '/Acme/Site';
        Folder::project($project);
        Folder::write($project . '/storage/database.sqlite', '');
        // Like the first action of the day in hub:disconnect.
        $builder = new Builder(static fn(): int => 0, static function (string $folder): int {
            Folder::write($folder . '/storage/backups/2026-01-01-daily.sqlite.gz', 'x');

            return 0;
        }, static function (): void {});

        $build = $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds', withContent: true);

        self::assertFileExists($build['folder'] . '/storage/database.sqlite');
        self::assertDirectoryDoesNotExist($build['folder'] . '/storage/backups');
    }

    public function testABuildWithoutContentNeverCarriesADatabase(): void
    {
        $project = $this->folder . '/Acme/Site';
        Folder::project($project);
        // Like bin/frootbox with SQLite: it opens the database and writes a cache.
        $builder = new Builder(static fn(): int => 0, static function (string $folder): int {
            Folder::write($folder . '/storage/database.sqlite', '');
            Folder::write($folder . '/var/cache/extensions.cache', 'built here');

            return 0;
        }, static function (): void {});

        $build = $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds');
        self::assertSame([], self::files($build['folder'] . '/storage'), 'Uploaded over a running website, it would replace its database.');
        self::assertSame([], self::files($build['folder'] . '/var'), 'The caches belong to the machine that built.');
        self::assertDirectoryExists($build['folder'] . '/var');

        Folder::write($project . '/storage/database.sqlite', 'content');
        $build = $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds', withContent: true, now: new \DateTimeImmutable('2026-01-01'));
        self::assertFileExists($build['folder'] . '/storage/database.sqlite', 'With content the database comes along.');
    }

    public function testADiffHoldsOnlyWhatChangedSinceTheBuildOnTheServer(): void
    {
        $builds = $this->folder . '/builds';
        $earlier = $builds . '/Acme/Site/20261106-091337';
        $build = $builds . '/Acme/Site/20261106-093006';

        // The earlier one with --with-content: database, media and caches are never part of a diff.
        foreach (['BUILD' => 'old', 'vendor/a.php' => 'same', 'vendor/b.php' => 'old', 'vendor/gone.php' => 'gone', 'public/.DS_Store' => 'finder', 'storage/database.sqlite' => 'content', 'public/media/1/a.jpg' => 'image', 'var/cache/x.php' => 'cache'] as $file => $content) {
            Folder::write($earlier . '/' . $file, $content);
        }

        foreach (['BUILD' => 'new', 'vendor/a.php' => 'same', 'vendor/b.php' => 'new', 'vendor/new/c.php' => 'new'] as $file => $content) {
            Folder::write($build . '/' . $file, $content);
        }

        $project = new Project('site.acme', 'site', $this->folder . '/Acme/Site', 'Acme', 'Site');
        self::assertSame($earlier, Builder::earlier($project, $builds, 'site-acme-20261106-091337' . "\n"), 'Copied from BUILD on the server.');
        self::assertSame($earlier, Builder::earlier($project, $builds, '20261106-091337'), 'Or only its time.');

        $diff = Builder::diff($earlier, $build, zip: true);

        self::assertSame($build . '-since-20261106-091337', $diff['folder']);
        self::assertSame(['BUILD', 'vendor/b.php', 'vendor/new/c.php'], self::files($diff['folder']));
        self::assertSame(3, $diff['files']);
        self::assertSame(['vendor/gone.php'], $diff['deleted'], 'Without what the Finder leaves.');
        self::assertSame("vendor/gone.php\n", file_get_contents((string) $diff['list']));
        self::assertFileExists((string) $diff['zip']);
    }

    public function testAForcedDiffAlsoHoldsTheContent(): void
    {
        $builds = $this->folder . '/builds';
        $earlier = $builds . '/Acme/Site/20261106-091337';
        $build = $builds . '/Acme/Site/20261106-093006';

        foreach (['vendor/a.php' => 'same', 'storage/database.sqlite' => 'old', 'storage/media/same.jpg' => 'same', 'public/media/1/gone.jpg' => 'gone', 'var/cache/x.php' => 'cache'] as $file => $content) {
            Folder::write($earlier . '/' . $file, $content);
        }

        foreach (['vendor/a.php' => 'same', 'storage/database.sqlite' => 'new', 'storage/media/same.jpg' => 'same', 'storage/media/new.jpg' => 'new', 'storage/backups/x.sqlite' => 'backup', 'var/cache/y.php' => 'cache'] as $file => $content) {
            Folder::write($build . '/' . $file, $content);
        }

        $diff = Builder::diff($earlier, $build, withContent: true);

        self::assertSame(['storage/database.sqlite', 'storage/media/new.jpg'], self::files($diff['folder']), 'Without caches and backups.');
        self::assertSame(['public/media/1/gone.jpg'], $diff['deleted']);
    }

    public function testTheLatestDiffAlwaysHasTheSameFolder(): void
    {
        $builds = $this->folder . '/builds';
        $project = new Project('site.acme', 'site', $this->folder . '/Acme/Site', 'Acme', 'Site');
        $latest = Builder::latest($project, $builds);
        self::assertSame($builds . '/Acme/Site/latest', $latest, 'A fixed folder for the FTP client.');

        Folder::write($builds . '/Acme/Site/20261106-091337/vendor/a.php', 'a');
        Folder::write($builds . '/Acme/Site/20261106-091337/vendor/gone.php', 'gone');
        Folder::write($builds . '/Acme/Site/20261106-093006/vendor/a.php', 'b');
        Builder::diff($builds . '/Acme/Site/20261106-091337', $builds . '/Acme/Site/20261106-093006', zip: true, fixed: $latest);
        self::assertSame(['vendor/a.php'], self::files($latest));
        self::assertFileExists($latest . '.deleted.txt');

        Folder::write($builds . '/Acme/Site/20261106-101003/vendor/a.php', 'b');
        Folder::write($builds . '/Acme/Site/20261106-101003/vendor/c.php', 'c');
        $diff = Builder::diff($builds . '/Acme/Site/20261106-093006', $builds . '/Acme/Site/20261106-101003', zip: true, fixed: $latest);
        self::assertSame($latest, $diff['folder']);
        self::assertSame(['vendor/c.php'], self::files($latest), 'Replaced, nothing of the last upload is left.');
        self::assertFileDoesNotExist($latest . '.deleted.txt');
        self::assertSame($latest . '.zip', $diff['zip']);

        $this->expectExceptionMessage('only holds the last upload');
        Builder::earlier($project, $builds, 'Acme/Site/latest');
    }

    public function testEachProjectHasAFolderOfItsBuilds(): void
    {
        $builder = new Builder(static fn(): int => 0, static fn(): int => 0, static function (): void {});
        $project = $this->folder . '/Acme/Site';
        Folder::project($project);

        $build = $builder->build(new Project('site.acme', 'site', $project, 'Acme', 'Site'), $this->folder . '/builds', now: new \DateTimeImmutable('2026-11-06 09:13:37'));

        self::assertSame($this->folder . '/builds/Acme/Site/20261106-091337', $build['folder']);
        self::assertSame("site-acme-20261106-091337\n", file_get_contents($build['folder'] . '/BUILD'), 'Its name on the server still says which project it is.');
        self::assertSame($this->folder . '/builds/sandbox', Builder::folder(new Project('sandbox', 'sandbox', $this->folder . '/sandbox', null, 'sandbox'), $this->folder . '/builds'), 'A project from workbench.yaml has no vendor.');
    }

    public function testFindsABuildFromBeforeTheFolderPerProject(): void
    {
        $builds = $this->folder . '/builds';
        $project = new Project('site.acme', 'site', $this->folder . '/Acme/Site', 'Acme', 'Site');
        Folder::write($builds . '/site-acme-20261106-091337/BUILD', "site-acme-20261106-091337\n");

        self::assertSame($builds . '/site-acme-20261106-091337', Builder::earlier($project, $builds, 'site-acme-20261106-091337'), 'The server may still run one.');
        self::assertSame('site-acme-20261106-091337', Builder::name($project, $builds . '/Acme/Site/20261106-091337'));
    }

    public function testADiffNeedsABuildOfTheSameProject(): void
    {
        $project = new Project('site.acme', 'site', $this->folder . '/Acme/Site', 'Acme', 'Site');
        Folder::write($this->folder . '/builds/Acme/Other/20261106-091337/BUILD', 'x');

        try {
            Builder::earlier($project, $this->folder . '/builds', 'other-acme-20261106-091337');
            self::fail('A build of another project.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('is no build of', $error->getMessage());
        }

        $this->expectExceptionMessage('There is no build');
        Builder::earlier($project, $this->folder . '/builds', 'site-acme-20990101-000000');
    }

    /**
     * @return list<string>
     */
    private static function files(string $folder): array
    {
        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                $files[] = substr($item->getPathname(), \strlen($folder) + 1);
            }
        }

        sort($files);

        return $files;
    }
}
