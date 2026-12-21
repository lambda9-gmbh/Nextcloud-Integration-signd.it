// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import TransferSettings from '@/settings/TransferSettings.vue'
import { transferApi, type TransferStatus } from '@/services/api'

const defaults: TransferStatus = {
	enabled: false, interval: 5, folder: '', mode: 'INDIVIDUAL', includeRejected: false,
	lastSuccess: null, syncError: null, pending: 0, errors: [],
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

	it('requires a fallback folder and sends backfill only for a new selection', async () => {
		const wrapper = await settings(defaults)
		expect(wrapper.find('select').exists()).toBe(false)
		await wrapper.get('input').setValue(true)
		expect(wrapper.get('input[type=text]').attributes()).toHaveProperty('required')
		await wrapper.get('input[type=text]').setValue('Final')
		await wrapper.get('select').setValue('COMPLETE')
		const checks = wrapper.findAll('input[type=checkbox]')
		await checks[1].setValue(true)
		await checks[2].setValue(true)
		const options = { enabled: true, interval: 5, mode: 'COMPLETE' as const, folder: 'Final', includeRejected: true }
		const save = vi.spyOn(transferApi, 'save').mockResolvedValue({ ...defaults, ...options })
		await wrapper.get('form').trigger('submit')
		await flushPromises()
		expect(save).toHaveBeenCalledWith(options, true)
		expect(wrapper.text()).toContain('Settings saved.')
		expect(wrapper.findAll('input[type=checkbox]')).toHaveLength(2)
		await wrapper.get('form').trigger('submit')
		expect(save).toHaveBeenLastCalledWith(options, false)
		await flushPromises()
		await wrapper.get('select').setValue('INDIVIDUAL')
		expect(wrapper.findAll('input[type=checkbox]')).toHaveLength(3)
	})

	it('queries later pages of failed transfers', async () => {
		const status = { ...defaults, enabled: true, folder: 'Final' }
		const wrapper = await settings({ ...status, moreErrors: true })
		vi.mocked(transferApi.status).mockResolvedValueOnce(status)
		await wrapper.findAll('button').find(b => b.text() === 'Next')!.trigger('click')
		await flushPromises()
		expect(transferApi.status).toHaveBeenLastCalledWith(50)
		expect(wrapper.text()).toContain('Previous')
	})

	it('shows failed documents and refreshes the queue after retry', async () => {
		const status = { ...defaults, enabled: true, folder: 'Final' }
		const wrapper = await settings({
			...status, pending: 1, errors: [{ code: 'TRANSFER_GONE', documentId: 'pdf-1', attempts: 2 }],
		})
		expect(wrapper.text()).toContain('no longer available')
		const retry = vi.spyOn(transferApi, 'retry').mockResolvedValue(status)
		await wrapper.get('li button').trigger('click')
		await flushPromises()
		expect(retry).toHaveBeenCalledWith('pdf-1')
		expect(wrapper.text()).toContain('Pending transfers: 0')
		expect(wrapper.find('li').exists()).toBe(false)
	})
})
