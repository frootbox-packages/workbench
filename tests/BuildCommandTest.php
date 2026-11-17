<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Workbench\Tests;

use Frootbox\Workbench\Console\BuildCommand;
use Frootbox\Workbench\Workbench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(BuildCommand::class)]
final class BuildCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = Folder::create();
        Folder::write($this->root . '/workbench.yaml', "domain: fb.localhost\nroots: [.]\n");
        Folder::write($this->root . '/Acme/Site/composer.json', '{}');
        Folder::write($this->root . '/Acme/Site/config/app.yaml', "app:\n  name: Site\n");
    }

    protected function tearDown(): void
    {
        Folder::remove($this->root);
    }

    /**
     * @return iterable<string, array{array<string, bool|string>, string}>
     */
    public static function refused(): iterable
    {
        yield 'content without the diff' => [['--with-content' => true, '--since' => 'site-acme-20261106-091337'], '--with-content and --since do not combine'];
        yield 'forced without a base' => [['--force-with-content' => true], '--force-with-content needs --since'];
        yield 'latest without a base' => [['--latest' => true], '--latest needs --since'];
    }

    /**
     * @param array<string, bool|string> $options
     */
    #[DataProvider('refused')]
    public function testRefusesOptionsThatDoNotCombineBeforeBuilding(array $options, string $message): void
    {
        $tester = new CommandTester(new BuildCommand(fn(): Workbench => Workbench::fromRoot($this->root)));
        $tester->execute(['project' => 'site', ...$options]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->root . '/var/workbench/builds', 'Nothing was built.');
    }
}
