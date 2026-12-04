import { resolve } from 'node:path'

/** The development site. Nothing in this suite may reach it. */
export const DEV_HOST = 'craft-5-boilerplate.ddev.site'

/** The E2E host, served from db_e2e by the switch in the root bootstrap.php. */
export const E2E_BASE_URL = 'https://e2e.craft-5-boilerplate.ddev.site'

export const BROWSER_DIR = resolve(import.meta.dirname, '..')

/** Signed-in admin session, written by e2e.setup.ts. Gitignored. */
export const STORAGE_STATE = resolve(BROWSER_DIR, '.auth/admin.json')

/** Repo root, where the craft executable and bootstrap.php live. */
export const REPO_ROOT = resolve(BROWSER_DIR, '../../../..')

export const FIXTURE_TOOL = resolve(BROWSER_DIR, 'fixtures/la-fixtures.php')
