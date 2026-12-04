import { seed } from '../support/fixtures'
import { expect, test } from '../support/test'

/**
 * The search field in the Links header drives Craft's admin table through
 * the component's own search term and handler, which are its internals
 * rather than its documented options. These pin that the field still narrows
 * the table live, keeps the address and the CSV link in step, and that the
 * bulk actions show in the table footer once a row is ticked.
 *
 * The fixture entry carries four broken links on four hosts under
 * la-e2e.test, two of them on body.la-e2e.test.
 */

test.beforeAll(() => {
    seed()
})

const rows = '#link-audit-table-wrap tbody tr'

test('typing in the header search narrows the table without a reload', async ({ page }) => {
    await page.goto('/admin/link-audit/links/broken')
    await expect(page.locator(rows)).toHaveCount(4)

    const marker = await page.evaluate(() => {
        ;(window as any).laNoReload = true

        return true
    })
    expect(marker).toBe(true)

    await page.locator('#link-audit-search').fill('body.la-e2e')

    await expect(page.locator(rows)).toHaveCount(2)
    await expect(page).toHaveURL(/[?&]search=body\.la-e2e/)
    await expect(page.locator('#link-audit-export')).toHaveAttribute('href', /search=body\.la-e2e/)
    expect(await page.evaluate(() => (window as any).laNoReload), 'the page did not reload').toBe(true)

    await page.locator('#link-audit-search').fill('')

    await expect(page.locator(rows)).toHaveCount(4)
    await expect(page.locator('#link-audit-export')).not.toHaveAttribute('href', /search=/)
})

test('a search in the address fills the field and the table', async ({ page }) => {
    await page.goto('/admin/link-audit/links/broken?search=block.la-e2e')

    await expect(page.locator('#link-audit-search')).toHaveValue('block.la-e2e')
    await expect(page.locator(rows)).toHaveCount(1)
})

test('the bulk actions sit in the table footer once a row is ticked', async ({ page }) => {
    await page.goto('/admin/link-audit/links/broken')
    await expect(page.locator(rows)).toHaveCount(4)

    const footerMenu = page.locator('.vue-admin-table-footer-actions')
    await expect(footerMenu).toBeHidden()

    await page.locator(`${rows} .checkbox`).first().click()

    await expect(footerMenu).toBeVisible()
    await footerMenu.getByRole('combobox').click()
    await expect(page.getByText('Check again', { exact: true })).toBeVisible()
    await expect(page.getByText('Ignore', { exact: true })).toBeVisible()
})
