import { execFileSync } from 'node:child_process'
import { mkdirSync } from 'node:fs'
import { dirname } from 'node:path'
import { devices, expect, test as setup } from '@playwright/test'
import { DEV_HOST, E2E_BASE_URL, REPO_ROOT, STORAGE_STATE } from './support/env'
import { fixtureTool } from './support/fixtures'

type Prepared = { userId: number; email: string; password: string }

/**
 * Proves the E2E host is serving db_e2e, brings that database up to date,
 * clears the plugin's scan data, and signs the E2E admin in. Every spec
 * depends on this, so nothing runs against a host that answers wrongly.
 */
setup('E2E host serves db_e2e and the admin is signed in', async ({ browser }) => {
    // Same device as the chromium project: Craft ties a session to the user
    // agent that started it (requireUserAgentAndIpForSession).
    const context = await browser.newContext({
        ...devices['Desktop Chrome'],
        baseURL: E2E_BASE_URL,
        ignoreHTTPSErrors: true,
    })
    const devRequests: string[] = []

    await context.route(
        (url) => url.hostname === DEV_HOST,
        async (route) => {
            devRequests.push(route.request().url())
            await route.abort('blockedbyclient')
        },
    )

    const whoami = await context.request.get('/e2e/whoami', { headers: { Accept: 'application/json' } })
    expect(whoami.status(), 'GET /e2e/whoami on the E2E host').toBe(200)
    expect(await whoami.json(), 'the E2E host must be serving db_e2e').toEqual({
        database: 'db_e2e',
        environment: 'e2e',
    })

    // craft up writes, so the console has to be shown to land on db_e2e too.
    const consoleDatabase = execFileSync(
        'php',
        ['-r', 'require "bootstrap.php"; echo getenv("CRAFT_DB_DATABASE");'],
        { cwd: REPO_ROOT, env: { ...process.env, CRAFT_E2E: '1' }, encoding: 'utf8' },
    )
    expect(consoleDatabase, 'CRAFT_E2E=1 must select db_e2e on the console').toBe('db_e2e')

    execFileSync('php', ['craft', 'up', '--interactive=0'], {
        cwd: REPO_ROOT,
        env: { ...process.env, CRAFT_E2E: '1' },
        stdio: 'ignore',
        timeout: 300_000,
    })

    const prepared = fixtureTool<Prepared>('prepare')

    const session = await context.request.get('/admin/actions/users/session-info', {
        headers: { Accept: 'application/json' },
    })
    expect(session.status()).toBe(200)
    const { csrfTokenName, csrfTokenValue } = await session.json()

    const login = await context.request.post('/admin/actions/users/login', {
        headers: { Accept: 'application/json' },
        form: {
            [csrfTokenName]: csrfTokenValue,
            loginName: prepared.email,
            password: prepared.password,
            rememberMe: '1',
        },
    })
    expect(login.status(), 'the login action').toBe(200)

    const page = await context.newPage()
    await page.goto('/admin/link-audit')
    await expect(page.locator('#main-content')).toBeVisible()

    mkdirSync(dirname(STORAGE_STATE), { recursive: true })
    await context.storageState({ path: STORAGE_STATE })

    expect(devRequests, 'requests to the development site').toEqual([])
    await context.close()
})
