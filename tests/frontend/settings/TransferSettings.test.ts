// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import TransferSettings from '@/settings/TransferSettings.vue'
import { transferApi, type PendingTransfer, type TransferStatus } from '@/services/api'

const defaults: TransferStatus = {
	enabled: false, interval: 5, folder: '', mode: 'INDIVIDUAL', includeRejected: false, backfill: false,
	lastSuccess: null, syncError: null, pending: 0, offset: 0, limit: 50, transfers: [],
}

const queued: PendingTransfer = {
	documentId: 'pdf-1', filename: 'Contract.pdf', userId: 'alice', attempts: 0, nextTry: 0, code: null,
}

async function settings(status: TransferStatus) {
	vi.spyOn(transferApi, 'status').mockResolvedValue(status)
	const wrapper = mount(TransferSettings, {
		global: { stubs: {
			NcSettingsSection: { template: '<section><slot /></section>' },
			NcButton: { template: '<button><slot /></button>' },
			NcNoteCard: { template: '<div><slot /></div>' },
		} },
	})
	await flushPromises()
	return wrapper
}

describe('TransferSettings', () => {
	afterEach(() => vi.restoreAllMocks())

	it('explains the Nextcloud cron requirement alongside the polling interval', async () => {
		const wrapper = await settings(defaults)
		expect(wrapper.find('#signd-cron-hint').exists()).toBe(false)
		await wrapper.get('input[type=checkbox]').setValue(true)
		const interval = wrapper.get('input[type=number]')
		const hint = wrapper.get('#' + interval.attributes('aria-describedby'))
		expect(hint.text()).toContain('select Cron for Nextcloud background jobs')
		expect(hint.text()).toContain('cannot run more often than cron.php')
	})

	it('requires a fallback folder and keeps the selected import option after saving', async () => {
		const wrapper = await settings(defaults)
		expect(wrapper.find('select').exists()).toBe(false)
		await wrapper.get('input').setValue(true)
		expect(wrapper.get('input[type=text]').attributes()).toHaveProperty('required')
		await wrapper.get('input[type=text]').setValue('Final')
		await wrapper.get('select').setValue('COMPLETE')
		const checks = wrapper.findAll('input[type=checkbox]')
		await checks[1].setValue(true)
		await checks[2].setValue(true)
		const options = { enabled: true, interval: 5, mode: 'COMPLETE' as const, folder: 'Final', includeRejected: true, backfill: true }
		const save = vi.spyOn(transferApi, 'save').mockResolvedValue({ ...defaults, ...options })
		await wrapper.get('form').trigger('submit')
		await flushPromises()
		expect(save).toHaveBeenCalledWith(options)
		expect(wrapper.text()).toContain('Settings saved.')
		expect(wrapper.findAll('input[type=checkbox]')).toHaveLength(3)
		expect(wrapper.findAll<HTMLInputElement>('input[type=checkbox]')[2].element.checked).toBe(true)
		await wrapper.get('select').setValue('INDIVIDUAL')
		await wrapper.get('form').trigger('submit')
		expect(save).toHaveBeenLastCalledWith({ ...options, mode: 'INDIVIDUAL' })
	})

	it('loads the saved preference and allows changing it without touching filters', async () => {
		const status = { ...defaults, enabled: true, folder: 'Final', backfill: true }
		const wrapper = await settings(status)
		const checkbox = wrapper.findAll<HTMLInputElement>('input[type=checkbox]')[2]
		expect(checkbox.element.checked).toBe(true)
		const save = vi.spyOn(transferApi, 'save').mockResolvedValue({ ...status, backfill: false })
		await checkbox.setValue(false)
		await wrapper.get('form').trigger('submit')
		await flushPromises()
		expect(save).toHaveBeenCalledWith(expect.objectContaining({ backfill: false }))
		expect(wrapper.findAll<HTMLInputElement>('input[type=checkbox]')[2].element.checked).toBe(false)
	})

	it('hides an empty queue without hiding sync errors or the check action', async () => {
		const wrapper = await settings({ ...defaults, enabled: true, syncError: 'TRANSFER_FAILED' })
		expect(wrapper.find('summary').exists()).toBe(false)
		expect(wrapper.text()).not.toContain('Pending transfers')
		expect(wrapper.text()).toContain('Transfer failed')
		expect(wrapper.text()).toContain('Check now')
	})

	it('shows queued, scheduled and blocked documents with their individual retry state', async () => {
		const nextTry = Math.floor(Date.now() / 1000) + 3600
		const wrapper = await settings({
			...defaults, enabled: true, pending: 3, transfers: [
				queued,
				{ ...queued, documentId: 'pdf-2', code: 'TRANSFER_WRITE', attempts: 2, nextTry },
				{ ...queued, documentId: 'pdf-3', filename: null, userId: '', code: 'TRANSFER_GONE', attempts: 1, nextTry: null },
			],
		})
		expect(wrapper.get('summary').text()).toBe('Pending transfers: 3')
		const rows = wrapper.findAll('tbody tr')
		expect(rows).toHaveLength(3)
		expect(rows[0].get('th').text()).toContain('Contract.pdf')
		expect(rows[0].get('small').text()).toBe('pdf-1')
		expect(rows[0].findAll('td').map(cell => cell.text())).toEqual([
			'alice', 'Waiting for processing', '0', 'Next cron run', 'Transfer now',
		])
		expect(rows[1].text()).toContain('Cannot write to the destination folder.')
		expect(rows[1].text()).toContain(new Date(nextTry * 1000).toLocaleString())
		expect(rows[1].findAll('td')[2].text()).toBe('2')
		expect(rows[2].text()).toContain('pdf-3')
		expect(rows[2].text()).toContain('Unknown')
		expect(rows[2].text()).toContain('no longer available')
		expect(rows[2].text()).toContain('Manual retry required')
		expect(rows[2].get('button').text()).toBe('Retry')
	})

	it('keeps the page on an individual retry and accepts a smaller queue from the server', async () => {
		const status = { ...defaults, enabled: true, folder: 'Final', pending: 51, transfers: [queued] }
		const wrapper = await settings(status)
		const last = { ...queued, documentId: 'pdf-51', code: 'TRANSFER_SPACE', attempts: 1 }
		vi.mocked(transferApi.status).mockResolvedValueOnce({ ...status, offset: 50, transfers: [last] })
		await wrapper.findAll('button').find(b => b.text() === 'Next')!.trigger('click')
		await flushPromises()
		expect(transferApi.status).toHaveBeenLastCalledWith(50)
		expect(wrapper.text()).toContain('Not enough storage space.')
		const retry = vi.spyOn(transferApi, 'retry').mockResolvedValue({ ...status, pending: 50 })
		await wrapper.get('tbody button').trigger('click')
		await flushPromises()
		expect(retry).toHaveBeenCalledWith('pdf-51', 50)
		expect(wrapper.text()).not.toContain('pdf-51')
		expect(wrapper.find('.signd-pagination').exists()).toBe(false)
	})

	it('can transfer a queued PDF immediately and hides the counter after success', async () => {
		const status = { ...defaults, enabled: true, folder: 'Final' }
		const wrapper = await settings({ ...status, pending: 1, transfers: [queued] })
		const retry = vi.spyOn(transferApi, 'retry').mockResolvedValue(status)
		await wrapper.get('tbody button').trigger('click')
		await flushPromises()
		expect(retry).toHaveBeenCalledWith('pdf-1', 0)
		expect(wrapper.text()).not.toContain('Pending transfers')
		expect(wrapper.find('details').exists()).toBe(false)
	})
})
