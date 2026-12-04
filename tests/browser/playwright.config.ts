import { existsSync } from 'node:fs'
import { defineConfig, devices } from '@playwright/test'
import { DEV_HOST, E2E_BASE_URL, STORAGE_STATE } from './support/env'

// Browsers live in DDEV's global cache rather than the container's home
// directory, which does not survive a rebuild.
const ddevCache = '/mnt/ddev-global-cache/playwright'

if (!process.env.PLAYWRIGHT_BROWSERS_PATH && existsSync(ddevCache)) {
    process.env.PLAYWRIGHT_BROWSERS_PATH = ddevCache
}

if (new URL(E2E_BASE_URL).hostname === DEV_HOST) {
    throw new Error(`Refusing to run: the base URL ${E2E_BASE_URL} is the development site.`)
}

/**
 * Browser tests for the Link Audit script on the entry edit screen.
 *
 * Local only. They run against the E2E host, which bootstrap.php points at the
 * db_e2e database, and the setup project refuses to continue unless that host
 * says so itself. Run through DDEV from the repo root:
 *
 *   ddev composer test:la:browser
 *
 * One worker: every spec rebuilds the same fixture entry.
 */
export default defineConfig({
    testDir: '.',
    testMatch: ['e2e.setup.ts', 'specs/**/*.spec.ts'],
    fullyParallel: false,
    workers: 1,
    forbidOnly: !!process.env.CI,
    retries: 0,
    timeout: 60_000,
    expect: { timeout: 10_000 },
    reporter: process.env.CI ? 'line' : [['list'], ['html', { open: 'never' }]],

    use: {
        baseURL: E2E_BASE_URL,
        // DDEV serves a self-signed certificate.
        ignoreHTTPSErrors: true,
        viewport: { width: 1440, height: 900 },
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },

    projects: [
        {
            name: 'setup',
            testMatch: 'e2e.setup.ts',
            // Setup posts the password to the login action, and a trace
            // records every request body.
            use: { trace: 'off' },
        },
        {
            name: 'chromium',
            testMatch: 'specs/**/*.spec.ts',
            dependencies: ['setup'],
            use: {
                ...devices['Desktop Chrome'],
                viewport: { width: 1440, height: 900 },
                storageState: STORAGE_STATE,
            },
        },
    ],
})
