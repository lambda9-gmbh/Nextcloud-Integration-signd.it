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
			includeRejected: false, backfill: false, lastSuccess: null, syncError: null, pending: 0, transfers: [], offset: 0, limit: 50 }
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

	test('expands pending transfers, retries one PDF and hides the empty queue', async ({ adminPage }) => {
		const settings = { enabled: true, interval: 5, folder: 'Final', mode: 'INDIVIDUAL',
			includeRejected: false, backfill: false, lastSuccess: null, syncError: null, offset: 0, limit: 50 }
		const transfers = [
			{ documentId: 'failed', filename: 'Contract.pdf', userId: 'alice', code: 'TRANSFER_GONE', attempts: 2, nextTry: null },
			{ documentId: 'queued', filename: 'Offer.pdf', userId: 'bob', code: null, attempts: 0, nextTry: 0 },
		]
		// Isolate the admin actions from any real documents in the development instance.
		await adminPage.route(/\/settings\/transfers(?:\/retry)?(?:\?.*)?$/, async route => {
			const request = route.request()
			if (request.method() === 'POST') {
				const index = transfers.findIndex(item => item.documentId === request.postDataJSON().documentId)
				if (index >= 0) transfers.splice(index, 1)
			}
			await route.fulfill({ json: { ...settings, pending: transfers.length, transfers } })
		})
		await adminPage.goto('/settings/admin/integration_signd')
		const form = adminPage.locator('.signd-transfer')
		await adminPage.locator('.signd-transfer, .signd-tabs').first().waitFor()
		test.skip(!await form.isVisible(), 'Requires an API key in the development instance')
		const toggle = form.locator('summary')
		await expect(toggle).toContainText('2')
		await expect(form.locator('table')).toBeHidden()
		await toggle.click()
		const rows = form.locator('tbody tr')
		await expect(rows).toHaveCount(2)
		await expect(rows.first()).toContainText('alice')
		await rows.first().getByRole('button').click()
		await expect(toggle).toContainText('1')
		await expect(rows).toHaveCount(1)
		await expect(rows.first()).toContainText('Offer.pdf')
		await rows.first().getByRole('button').click()
		await expect(toggle).toHaveCount(0)
	})
})
