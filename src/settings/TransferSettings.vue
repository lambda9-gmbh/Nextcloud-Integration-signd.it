<!--
  SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
    <NcSettingsSection :name="t('integration_signd', 'Automatic PDF transfers')">
        <div class="signd-transfer">
            <NcNoteCard v-if="error" type="error">{{ error }}</NcNoteCard>
            <form v-if="status" @submit.prevent="save">
                <fieldset :disabled="busy">
                    <label class="choice">
                        <input v-model="options.enabled" type="checkbox">
                        {{ t('integration_signd', 'Automatically save finished PDFs in Nextcloud') }}
                    </label>
                    <template v-if="options.enabled">
                        <label>
                            {{ t('integration_signd', 'Polling interval in minutes') }}
                            <input v-model.number="options.interval" type="number" min="1" max="1440" required>
                        </label>
                        <label>
                            {{ t('integration_signd', 'Fallback folder in each initiator’s files') }}
                            <input v-model.trim="options.folder" type="text" placeholder="signd.it" required maxlength="1024">
                        </label>
                        <label>
                            {{ t('integration_signd', 'Group transfers') }}
                            <select v-model="options.mode">
                                <option value="INDIVIDUAL">{{ t('integration_signd', 'Save each PDF as soon as it is ready') }}</option>
                                <option value="COMPLETE">{{ t('integration_signd', 'Wait for the entire group') }}</option>
                            </select>
                        </label>
                        <label class="choice">
                            <input v-model="options.includeRejected" type="checkbox">
                            {{ t('integration_signd', 'Include PDFs with rejected signatures') }}
                        </label>
                        <label v-if="resetCursor" class="choice">
                            <input v-model="backfill" type="checkbox">
                            {{ t('integration_signd', 'Also import previously completed PDFs') }}
                        </label>
                    </template>
                    <div class="actions">
                        <NcButton type="submit" variant="primary" :disabled="busy">{{ t('integration_signd', 'Save') }}</NcButton>
                        <span v-if="saved" role="status">{{ t('integration_signd', 'Settings saved.') }}</span>
                    </div>
                </fieldset>
            </form>
            <section v-if="status?.enabled" aria-live="polite">
                <NcNoteCard v-if="status.syncError" type="error">{{ message(status.syncError) }}</NcNoteCard>
                <p>{{ t('integration_signd', 'Last successful check: {time}', { time: lastSuccess }) }}</p>
                <p>{{ t('integration_signd', 'Pending transfers: {count}', { count: status.pending }) }}</p>
                <ul>
                    <li v-for="item in status.errors" :key="item.documentId">
                        <code>{{ item.documentId }}</code>
                        <div class="actions">
                            {{ message(item.code) }}
                            <NcButton :disabled="busy" @click="retry(item.documentId)">{{ t('integration_signd', 'Retry') }}</NcButton>
                        </div>
                    </li>
                </ul>
                <div v-if="offset || status.moreErrors" class="actions">
                    <NcButton :disabled="busy || !offset" @click="page(offset - 50)">{{ t('integration_signd', 'Previous') }}</NcButton>
                    <NcButton :disabled="busy || !status.moreErrors" @click="page(offset + 50)">{{ t('integration_signd', 'Next') }}</NcButton>
                </div>
                <NcButton :disabled="busy" @click="retry()">{{ t('integration_signd', 'Check now') }}</NcButton>
            </section>
            <NcButton v-if="!status && error" :disabled="busy" @click="load">{{ t('integration_signd', 'Retry') }}</NcButton>
        </div>
    </NcSettingsSection>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import { translate as t } from '@nextcloud/l10n'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { transferApi, errorCodeMessages, extractErrorMessage, type TransferOptions, type TransferStatus } from '../services/api'

export default defineComponent({
    name: 'TransferSettings',
    components: { NcSettingsSection, NcButton, NcNoteCard },
    data() {
        return {
            status: null as TransferStatus | null,
            options: { enabled: false, interval: 5, folder: '', mode: 'INDIVIDUAL', includeRejected: false } as TransferOptions,
            backfill: false,
            offset: 0,
            busy: false,
            saved: false,
            error: '',
        }
    },
    computed: {
        resetCursor(): boolean {
            return !this.status?.enabled || this.status.mode !== this.options.mode
                || this.status.includeRejected !== this.options.includeRejected || this.status.syncError === 'TRANSFER_SOURCE'
        },
        lastSuccess(): string {
            return this.status?.lastSuccess ? new Date(this.status.lastSuccess * 1000).toLocaleString() : '—'
        },
    },
    watch: {
        options: { deep: true, handler() { this.saved = false } },
    },
    mounted() {
        this.load()
    },
    methods: {
        t,
        message(code: string) {
            return errorCodeMessages[code]?.() ?? errorCodeMessages.TRANSFER_FAILED()
        },
        async request(action: () => Promise<TransferStatus>, offset = 0) {
            this.error = ''
            this.saved = false
            this.busy = true
            try {
                this.status = await action()
                this.offset = offset
            } catch (e) {
                this.error = extractErrorMessage(e, this.message('TRANSFER_FAILED'))
            } finally {
                this.busy = false
            }
        },
        async page(offset: number) {
            await this.request(() => transferApi.status(offset), offset)
        },
        async load() {
            await this.request(() => transferApi.status())
            if (this.status) {
                const { enabled, interval, folder, mode, includeRejected } = this.status
                this.options = { enabled, interval, folder, mode, includeRejected }
            }
        },
        async save() {
            await this.request(() => transferApi.save(this.options, this.resetCursor && this.backfill))
            if (!this.error) {
                this.backfill = false
                this.saved = true
            }
        },
        async retry(documentId = '') {
            await this.request(() => transferApi.retry(documentId))
        },
    },
})
</script>

<style scoped>
.signd-transfer {
    max-width: 620px;
    overflow-wrap: anywhere;
}
fieldset, section, label:not(.choice) {
    display: grid;
    gap: 6px;
}
fieldset, section {
    gap: 16px;
    margin-top: 16px;
    min-width: 0;
}
.actions, .choice {
    display: flex;
    align-items: center;
    gap: 10px;
}
input[type="number"] {
    width: 110px;
}
input[type="text"], select {
    max-width: 100%;
    width: 100%;
}
li {
    padding: 8px 0;
    border-top: 1px solid var(--color-border);
}
</style>
