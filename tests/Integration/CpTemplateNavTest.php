<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\linkaudit\LinkAudit;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// A control-panel page sets selectedSubnavItem, and Craft highlights that entry
// while the page is open. A page that does not set one leaves the whole subnav
// unlit: the section is open, nothing in it is marked, and a reader working
// through a list of URLs loses where they came from. The URL detail page was
// the one page missing it.
//
// Pinned across every template that extends the control-panel layout rather
// than on the pages that exist today, so a new screen cannot arrive without it.
// ---------------------------------------------------------------------------

/** Every template of this plugin that renders a control-panel page. */
function cpPageTemplates(): array
{
    $root = dirname(__DIR__, 2) . '/src/templates';
    $pages = [];

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($files as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'twig') {
            continue;
        }

        $source = (string)file_get_contents($file->getPathname());

        $name = substr($file->getPathname(), strlen($root) + 1);

        // A layout is not a page. Where one names the entry, every page
        // extending it belongs under that entry, and the checks follow the
        // page up to it.
        if (str_starts_with($name, '_layouts/')) {
            continue;
        }

        $extendsCp = str_contains($source, "extends '_layouts/cp'");
        $extendsOwnLayout = str_contains($source, "extends 'link-audit/_layouts/");

        if ($extendsCp || $extendsOwnLayout) {
            $pages[$name] = $source;
        }
    }

    return $pages;
}

/**
 * The subnav entry a template marks, set on the page itself or on one of the
 * plugin's own layouts it extends.
 */
function cpSubnavItem(string $source): ?string
{
    if (preg_match("/selectedSubnavItem\s*=\s*'([^']+)'/", $source, $m)) {
        return $m[1];
    }

    if (!preg_match("#extends 'link-audit/(_layouts/[^']+)'#", $source, $m)) {
        return null;
    }

    $layout = dirname(__DIR__, 2) . '/src/templates/' . $m[1] . '.twig';

    return is_file($layout) ? cpSubnavItem((string)file_get_contents($layout)) : null;
}

it('finds the control-panel pages at all', function() {
    // Without this the check below passes on a plugin that renders no pages,
    // which is what a rename of the layout would leave behind.
    expect(cpPageTemplates())->not->toBeEmpty();
});

it('marks a subnav entry on every control-panel page', function() {
    $missing = array_keys(array_filter(
        cpPageTemplates(),
        static fn(string $source): bool => cpSubnavItem($source) === null,
    ));

    expect($missing)->toBe([]);
});

it('only names subnav entries the plugin actually registers', function() {
    // The nav is built for whoever is asking, and answers nothing at all to
    // somebody who may not read the reports.
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    // A handle that names nothing highlights nothing, which looks the same as
    // setting none at all.
    $handles = array_keys(LinkAudit::getInstance()->getCpNavItem()['subnav'] ?? []);
    $unknown = [];

    foreach (cpPageTemplates() as $name => $source) {
        $handle = cpSubnavItem($source);

        if ($handle !== null && !in_array($handle, $handles, true)) {
            $unknown[] = "$name → '$handle'";
        }
    }

    expect($handles)->not->toBeEmpty()
        ->and($unknown)->toBe([]);
});
