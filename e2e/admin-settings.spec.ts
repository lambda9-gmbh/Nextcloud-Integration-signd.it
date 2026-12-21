import { test, expect } from './fixtures/auth'

test.describe('Admin Settings', () => {
	test('signd.it settings section is visible', async ({ adminPage }) => {
		await adminPage.goto('/settings/admin/integration_signd')

		// The admin settings page should contain the signd.it settings section
		const heading = adminPage.locator('text=signd.it')
		await expect(heading.first()).toBeVisible({ timeout: 10_000 })
	})

	test('transfer settings support groups and explicit backfill', async ({ adminPage }) => {
		const settings = { enabled: false, interval: 5, folder: '', mode: 'INDIVIDUAL',
			includeRejected: false, lastSuccess: null, syncError: null, pending: 0, errors: [] }
		// Exercise the real form without changing the configured connection or cursor.
		await adminPage.route(/\/settings\/transfers(?:\?.*)?$/, async route => {
			const request = route.request()
			const data = request.method() === 'POST' ? request.postDataJSON() : {}
			await route.fulfill({ json: { ...settings, ...data } })
		})
		await adminPage.goto('/settings/admin/integration_signd')
		const form = adminPage.locator('.signd-transfer')
		await adminPage.locator('.signd-transfer, .signd-tabs').first().waitFor()
		test.skip(!await form.isVisible(), 'Requires an API key in the development instance')
		await form.locator('input[type=checkbox]').first().check()
		await form.locator('select').selectOption('COMPLETE')
		await form.locator('input[type=text]').fill('Final')
		await form.locator('input[type=checkbox]').last().check()
		const request = adminPage.waitForRequest(r => r.url().endsWith('/settings/transfers') && r.method() === 'POST')
		await form.locator('button[type=submit]').click()
		expect((await request).postDataJSON()).toMatchObject({
			enabled: true, interval: 5, folder: 'Final', includeRejected: false, mode: 'COMPLETE', backfill: true,
		})
		await expect(form.locator('[role=status]')).toBeVisible()
		await expect(form.locator('input[type=checkbox]')).toHaveCount(2)
	})
})
