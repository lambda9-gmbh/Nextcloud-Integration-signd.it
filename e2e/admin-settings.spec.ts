import { test, expect } from './fixtures/auth'

test.describe('Admin Settings', () => {
	test('signd.it settings section is visible', async ({ adminPage }) => {
		await adminPage.goto('/settings/admin/integration_signd')

		// The admin settings page should contain the signd.it settings section
		const heading = adminPage.locator('text=signd.it')
		await expect(heading.first()).toBeVisible({ timeout: 10_000 })
	})

	test('transfer settings retain the import preference after saving and reloading', async ({ adminPage }) => {
		const settings = { enabled: false, interval: 5, folder: '', mode: 'INDIVIDUAL',
			includeRejected: false, backfill: false, lastSuccess: null, syncError: null, pending: 0, errors: [] }
		// Exercise the real form without changing the configured connection or cursor.
		await adminPage.route(/\/settings\/transfers(?:\?.*)?$/, async route => {
			const request = route.request()
			if (request.method() === 'POST') Object.assign(settings, request.postDataJSON())
			await route.fulfill({ json: settings })
		})
		await adminPage.goto('/settings/admin/integration_signd')
		const form = adminPage.locator('.signd-transfer')
		await adminPage.locator('.signd-transfer, .signd-tabs').first().waitFor()
		test.skip(!await form.isVisible(), 'Requires an API key in the development instance')
		await form.locator('input[type=checkbox]').first().check()
		await form.locator('select').selectOption('COMPLETE')
		await form.locator('input[type=text]').fill('Final')
		const backfill = form.locator('input[type=checkbox]').nth(2)
		await backfill.check()
		const request = adminPage.waitForRequest(r => r.url().endsWith('/settings/transfers') && r.method() === 'POST')
		await form.locator('button[type=submit]').click()
		expect((await request).postDataJSON()).toMatchObject({
			enabled: true, interval: 5, folder: 'Final', includeRejected: false, mode: 'COMPLETE', backfill: true,
		})
		await expect(form.locator('[role=status]')).toBeVisible()
		await expect(backfill).toBeChecked()
		await adminPage.reload()
		await expect(backfill).toBeChecked()
		await backfill.uncheck()
		await form.locator('button[type=submit]').click()
		await expect(form.locator('[role=status]')).toBeVisible()
		await adminPage.reload()
		await expect(backfill).toBeVisible()
		await expect(backfill).not.toBeChecked()
	})
})
