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
                        <div class="polling-interval">
                            <label for="signd-polling-interval">{{ t('integration_signd', 'Polling interval in minutes') }}</label>
                            <input id="signd-polling-interval" v-model.number="options.interval"
                                type="number" min="1" max="1440" required aria-describedby="signd-cron-hint">
                            <p id="signd-cron-hint">
                                {{ t('integration_signd', 'For reliable automatic checks, select Cron for Nextcloud background jobs. Automatic checks cannot run more often than cron.php.') }}
                            </p>
                        </div>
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
                        <label class="choice">
                            <input v-model="options.backfill" type="checkbox">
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
                <details v-if="status.pending > 0" class="pending">
                    <summary id="signd-pending-label">
                        {{ t('integration_signd', 'Pending transfers: {count}', { count: status.pending }) }}
                    </summary>
                    <div class="pending-table">
                        <table aria-labelledby="signd-pending-label" :aria-busy="busy">
                            <thead>
                                <tr>
                                    <th scope="col">{{ t('integration_signd', 'Document') }}</th>
                                    <th scope="col">{{ columns.user }}</th>
                                    <th scope="col">{{ columns.status }}</th>
                                    <th scope="col">{{ columns.attempts }}</th>
                                    <th scope="col">{{ columns.next }}</th>
                                    <th scope="col">{{ t('integration_signd', 'Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in status.transfers" :key="item.documentId">
                                    <th :id="'signd-doc-' + item.documentId" scope="row">
                                        {{ item.filename || item.documentId }}
                                        <small v-if="item.filename">{{ item.documentId }}</small>
                                    </th>
                                    <td :data-label="columns.user">{{ item.userId || t('integration_signd', 'Unknown') }}</td>
                                    <td :data-label="columns.status">
                                        <span v-if="item.code" class="failed">{{ message(item.code) }}</span>
                                        <span v-else>{{ t('integration_signd', 'Waiting for processing') }}</span>
                                    </td>
                                    <td :data-label="columns.attempts">{{ item.attempts }}</td>
                                    <td :data-label="columns.next">{{ nextAttempt(item.nextTry) }}</td>
                                    <td>
                                        <NcButton :disabled="busy || paused"
                                            :aria-describedby="'signd-doc-' + item.documentId"
                                            @click="retry(item.documentId)">
                                            {{ item.attempts ? t('integration_signd', 'Retry') : t('integration_signd', 'Transfer now') }}
                                        </NcButton>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <OverviewPagination v-if="status.pending > status.limit"
                        :offset="status.offset" :limit="status.limit" :total="status.pending"
                        @prev="page(status.offset - status.limit)"
                        @next="page(status.offset + status.limit)" />
                </details>
                <NcButton :disabled="busy || paused" @click="retry()">{{ t('integration_signd', 'Check now') }}</NcButton>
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
import OverviewPagination from '../components/overview/OverviewPagination.vue'
import { transferApi, errorCodeMessages, extractErrorMessage, type TransferOptions, type TransferStatus } from '../services/api'

export default defineComponent({
    name: 'TransferSettings',
    components: { NcSettingsSection, NcButton, NcNoteCard, OverviewPagination },
    data() {
        return {
            columns: {
                user: t('integration_signd', 'User'),
                status: t('integration_signd', 'Status'),
                attempts: t('integration_signd', 'Attempts'),
                next: t('integration_signd', 'Next attempt'),
            },
            status: null as TransferStatus | null,
            options: { enabled: false, interval: 5, folder: '', mode: 'INDIVIDUAL', includeRejected: false, backfill: false } as TransferOptions,
            busy: false,
            saved: false,
            error: '',
        }
    },
    computed: {
        paused(): boolean {
            return this.status?.syncError === 'TRANSFER_SOURCE'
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
        nextAttempt(timestamp: number | null): string {
            if (this.paused) return t('integration_signd', 'Paused')
            if (timestamp === null) return t('integration_signd', 'Manual retry required')
            if (timestamp * 1000 <= Date.now()) return t('integration_signd', 'Next cron run')
            return new Date(timestamp * 1000).toLocaleString()
        },
        async request(action: () => Promise<TransferStatus>) {
            if (this.busy) return
            this.error = ''
            this.saved = false
            this.busy = true
            try {
                this.status = await action()
            } catch (e) {
                this.error = extractErrorMessage(e, this.message('TRANSFER_FAILED'))
            } finally {
                this.busy = false
            }
        },
        async page(offset: number) {
            await this.request(() => transferApi.status(offset))
        },
        async load() {
            await this.request(() => transferApi.status())
            if (this.status) {
                const { enabled, interval, folder, mode, includeRejected, backfill } = this.status
                this.options = { enabled, interval, folder, mode, includeRejected, backfill }
            }
        },
        async save() {
            await this.request(() => transferApi.save(this.options))
            this.saved = !this.error
        },
        async retry(documentId = '') {
            await this.request(() => transferApi.retry(documentId, this.status?.offset))
        },
    },
})
</script>

<style scoped>
.signd-transfer {
    max-width: 1100px;
    overflow-wrap: anywhere;
}
form {
    max-width: 620px;
}
fieldset, section, label:not(.choice), .polling-interval {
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
#signd-cron-hint {
    color: var(--color-text-maxcontrast);
    margin: 0;
}
input[type="text"], select {
    max-width: 100%;
    width: 100%;
}
.pending {
    min-width: 0;
    container-type: inline-size;
}
.pending summary {
    display: flex;
    align-items: center;
    gap: 12px;
    width: fit-content;
    cursor: pointer;
    font-weight: bold;
    color: var(--color-main-text);
    padding-block: 8px;
}
.pending summary::after {
    content: '';
    width: 7px;
    height: 7px;
    border: solid currentColor;
    border-width: 0 2px 2px 0;
    transform: rotate(45deg);
}
.pending[open] summary::after {
    transform: rotate(225deg);
}
.pending summary:hover {
    text-decoration: underline;
}
.pending-table {
    overflow-x: auto;
}
.pending-table table {
    width: 100%;
    min-width: 760px;
}
.pending-table th, .pending-table td {
    height: auto;
    white-space: normal;
    padding: 10px 8px;
    text-align: start;
    vertical-align: middle;
    border-bottom: 1px solid var(--color-border);
}
.pending-table th[scope="row"] {
    width: 24%;
}
.pending-table thead th {
    white-space: nowrap;
    font-weight: bold;
}
.pending-table td:nth-child(2) {
    min-width: 90px;
}
.pending-table td:nth-child(5) {
    min-width: 125px;
}
.pending-table small {
    display: block;
    color: var(--color-text-maxcontrast);
    font-weight: normal;
}
.pending-table .failed::before {
    content: '';
    display: inline-block;
    width: 8px;
    height: 8px;
    margin-inline-end: 6px;
    border-radius: 50%;
    background: var(--color-text-error);
}
@container (max-width: 759px) {
    .pending-table table, .pending-table tbody, .pending-table tr {
        display: block;
        height: auto;
        min-width: 0;
    }
    .pending-table thead {
        position: absolute;
        clip-path: inset(50%);
    }
    .pending-table tr {
        border-top: 1px solid var(--color-border);
        padding-block: 10px;
    }
    .pending-table th[scope="row"], .pending-table td {
        display: block;
        width: 100%;
        border: 0;
        padding: 4px 0;
    }
    .pending-table td[data-label] {
        display: grid;
        grid-template-columns: 35% 1fr;
        gap: 8px;
    }
    .pending-table td[data-label]::before {
        content: attr(data-label);
        color: var(--color-text-maxcontrast);
    }
}
</style>
