import { execFileSync } from 'node:child_process'
import { FIXTURE_TOOL, REPO_ROOT } from './env'

/** One link on the fixture entry, as the reference table holds it. */
export type FixtureReference = {
    id: number
    url: string
    fieldHandle: string | null
    elementId: number
}

/** What `seed` leaves in db_e2e. */
export type Fixture = {
    entryId: number
    /** The entry's edit screen, as a path on the E2E host. */
    editPath: string
    /** The Matrix entry inside laBlocks. */
    blockId: number
    references: FixtureReference[]
}

/**
 * Runs the PHP fixture tool against db_e2e and returns its JSON output.
 *
 * CRAFT_E2E=1 is what points the root bootstrap at db_e2e; the tool refuses
 * to run without it and checks the connected database again itself.
 */
export function fixtureTool<T = unknown>(...args: string[]): T {
    let stdout: string

    try {
        stdout = execFileSync('php', [FIXTURE_TOOL, ...args], {
            cwd: REPO_ROOT,
            env: { ...process.env, CRAFT_E2E: '1' },
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
            timeout: 120_000,
        })
    } catch (error: any) {
        const detail = String(error.stderr || error.stdout || error.message).trim()
        throw new Error(`la-fixtures.php ${args.join(' ')} failed: ${detail}`)
    }

    const line = stdout.trim().split('\n').pop() ?? ''

    return JSON.parse(line) as T
}

/** Rebuilds the fixture entry with every one of its links broken. */
export function seed(): Fixture {
    return fixtureTool<Fixture>('seed')
}

/** The fixture's reference for a URL. */
export function reference(fixture: Fixture, url: string): FixtureReference {
    const found = fixture.references.find((row) => row.url === url)

    if (!found) {
        throw new Error(`No reference to ${url} on the fixture entry.`)
    }

    return found
}
