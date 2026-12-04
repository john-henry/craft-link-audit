import { test as base, expect } from '@playwright/test'
import { DEV_HOST } from './env'

type Fixtures = {
    /** Aborts and fails on any request to the development site. */
    blockDevHost: void
}

export const test = base.extend<Fixtures>({
    blockDevHost: [
        async ({ context }, use) => {
            const attempted: string[] = []

            await context.route(
                (url) => url.hostname === DEV_HOST,
                async (route) => {
                    attempted.push(route.request().url())
                    await route.abort('blockedbyclient')
                },
            )

            await use()

            expect(attempted, 'requests to the development site').toEqual([])
        },
        { auto: true },
    ],
})

export { expect }
