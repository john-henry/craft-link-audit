import { seed } from '../support/fixtures'
import { expect, test } from '../support/test'

/**
 * Craft's admin table draws each row's tick box as a div that only answers a
 * click, and Garnish's HUD carries no role, so the Links screen adds both.
 * These pin that a keyboard user can tick a row and reach the bulk actions,
 * and that the Filter button opens a named dialog and gets focus back.
 */

test.beforeAll(() => {
    seed()
})

const rows = '#link-audit-table-wrap tbody tr'

test('a row can be ticked from the keyboard and says it is ticked', async ({ page }) => {
    await page.goto('/admin/link-audit/links/broken')
    await expect(page.locator(rows)).toHaveCount(4)

    const box = page.locator(rows).first().getByRole('checkbox', { name: /^Select / })
    await expect(box).toHaveAttribute('aria-checked', 'false')

    await box.focus()
    await page.keyboard.press('Space')

    await expect(box).toHaveAttribute('aria-checked', 'true')
    await expect(page.locator('.vue-admin-table-footer-actions')).toBeVisible()

    await page.keyboard.press('Enter')
    await expect(box).toHaveAttribute('aria-checked', 'false')
})

test('Filter opens a named dialog and Escape hands focus back', async ({ page }) => {
    await page.goto('/admin/link-audit/links/broken')

    const button = page.locator('#link-audit-filter-btn')
    await button.focus()
    await page.keyboard.press('Enter')

    const dialog = page.getByRole('dialog', { name: 'Filter' })
    await expect(dialog).toBeVisible()
    await expect(button).toHaveAttribute('aria-expanded', 'true')
    await expect(dialog.locator('select').first()).toBeFocused()

    await page.keyboard.press('Escape')

    await expect(dialog).toBeHidden()
    await expect(button).toHaveAttribute('aria-expanded', 'false')
    await expect(button).toBeFocused()
})
