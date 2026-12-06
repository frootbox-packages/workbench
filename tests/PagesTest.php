<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Workbench\Tests;

use Frootbox\Workbench\Http\Pages;
use Frootbox\Workbench\Project\Project;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Pages::class)]
final class PagesTest extends TestCase
{
    public function testTheStartPageGroupsByVendorInAlphabeticalOrder(): void
    {
        $projects = [
            'sandbox' => new Project('sandbox', 'sandbox', '/tmp/sandbox', null, 'sandbox'),
            'zeta.acme' => new Project('zeta.acme', 'zeta', '/r/Acme/Zeta', 'Acme', 'Zeta'),
            'shop.bohnen' => new Project('shop.bohnen', 'shop', '/r/bohnen/Shop', 'bohnen', 'Shop'),
            'alpha.acme' => new Project('alpha.acme', 'alpha', '/r/Acme/alpha', 'Acme', 'alpha'),
        ];

        $groups = Pages::byVendor($projects);
        $names = array_map(static fn(array $members): array => array_map(static fn(Project $project): string => $project->name, $members), $groups);

        self::assertSame(['Acme' => ['alpha.acme', 'zeta.acme'], 'bohnen' => ['shop.bohnen'], 'Other' => ['sandbox']], $names);
    }
}
