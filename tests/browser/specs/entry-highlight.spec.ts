import type { Locator, Page } from '@playwright/test'
import { type Fixture, reference, seed } from '../support/fixtures'
import { expect, test } from '../support/test'

/**
 * The script the Link Audit panel adds to the entry edit screen: it reads the
 * report's #la-field-, #la-block- and #la-ref- fragments, opens the tab that
 * holds the target, scrolls to it, outlines it and moves focus there, and the
 * panel's own links do the same without leaving the page.
 *
 * The fixture entry carries one broken link in each place the script has to
 * find: a Link field on the first tab, two anchors in a CKEditor field
 * on the second tab, and a CKEditor field inside a Matrix entry shown as a
 * card.
 */

const NOT_FOUND = "This occurrence couldn't be located on the page."

let fixture: Fixture

test.beforeAll(() => {
    fixture = seed()
})

/** Opens the fixture's edit screen with a fragment. */
async function openAt(page: Page, fragment: string): Promise<void> {
    await page.goto(`${fixture.editPath}#${fragment}`)
    await expect(page.locator('#main-form')).toBeVisible()
}

/** The script's outline is on the element and focus has moved to it. */
async function expectHighlighted(target: Locator): Promise<void> {
    await expect(target).toHaveAttribute('style', /outline: 3px solid/)
    await expect(target).toBeFocused()
}

/**
 * The script's outline is on an anchor in rich text, the editor has focus,
 * and the caret sits inside the anchor, since the anchor itself can't be
 * focused. The outline is the script's own DOM style, so it must never reach
 * the content CKEditor would save.
 */
async function expectCaretOn(anchor: Locator): Promise<void> {
    const editable = anchor.locator('xpath=ancestor::*[@contenteditable="true"][1]')

    await expect(anchor).toHaveAttribute('style', /outline: 3px solid/)
    await expect(editable).toBeFocused()
    expect(
        await anchor.evaluate((node) => {
            const selection = window.getSelection()

            return !!selection && selection.isCollapsed && node.contains(selection.anchorNode)
        }),
        'a collapsed caret inside the anchor',
    ).toBe(true)
    expect(
        await editable.evaluate((node: any) => node.ckeditorInstance?.getData() ?? ''),
        'the editor data',
    ).not.toContain('outline')
}

function tab(page: Page, name: string): Locator {
    return page.locator('a[role="tab"]', { hasText: name })
}

function bodyAnchor(page: Page, href: string): Locator {
    return page.locator(`#fields-laBody-field a[href="${href}"]`).first()
}

test('a field fragment lands on the field on the open tab', async ({ page }) => {
    await openAt(page, 'la-field-laLink')

    await expectHighlighted(page.locator('#fields-laLink-field'))
})

test('a field fragment opens the tab the field is on', async ({ page }) => {
    await openAt(page, 'la-field-laBody')

    await expect(tab(page, 'tab 2')).toHaveAttribute('aria-selected', 'true')
    await expectHighlighted(page.locator('#fields-laBody-field'))
})

test('a reference fragment lands on the anchor itself inside rich text', async ({ page }) => {
    const second = reference(fixture, 'https://body.la-e2e.test/second')

    await openAt(page, `la-ref-${second.id}`)

    await expect(tab(page, 'tab 2')).toHaveAttribute('aria-selected', 'true')
    await expectCaretOn(bodyAnchor(page, second.url))
    await expect(bodyAnchor(page, 'https://body.la-e2e.test/first')).not.toHaveAttribute(
        'style',
        /outline/,
    )
})

test('a block fragment lands on the Matrix entry shown as a card', async ({ page }) => {
    await openAt(page, `la-block-${fixture.blockId}--laBlocks`)

    await expectHighlighted(page.locator(`#fields-laBlocks-field [data-id="${fixture.blockId}"]`).first())
})

test('a reference fragment for a link in a Matrix entry lands on its card', async ({ page }) => {
    const nested = reference(fixture, 'https://block.la-e2e.test/nested')

    await openAt(page, `la-ref-${nested.id}`)

    await expectHighlighted(page.locator(`#fields-laBlocks-field [data-id="${fixture.blockId}"]`).first())
})

test('a panel link shows the spot without leaving the page', async ({ page }) => {
    await page.goto(fixture.editPath)

    const link = page.locator('.link-audit-panel__url > a[data-la-field="laLink"]')
    await expect(link).toBeVisible()
    await link.click()

    await expectHighlighted(page.locator('#fields-laLink-field'))
    expect(new URL(page.url()).pathname).toBe(fixture.editPath)
})

test('a panel link for rich text on another tab opens the tab and finds the anchor', async ({ page }) => {
    await page.goto(fixture.editPath)

    const href = 'https://body.la-e2e.test/first'
    await page.locator(`.link-audit-panel__url > a[data-la-href="${href}"]`).click()

    await expect(tab(page, 'tab 2')).toHaveAttribute('aria-selected', 'true')
    await expectCaretOn(bodyAnchor(page, href))
    expect(new URL(page.url()).pathname).toBe(fixture.editPath)
})

test('a fragment that matches nothing says so', async ({ page }) => {
    await openAt(page, 'la-field-noSuchField')

    await expect(page.getByText(NOT_FOUND, { exact: false })).toBeAttached()
    await expect(page.locator('[style*="outline: 3px solid"]')).toHaveCount(0)
})
