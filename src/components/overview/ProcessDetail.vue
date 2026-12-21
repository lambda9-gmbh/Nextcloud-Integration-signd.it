<!--
  SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
  SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
    <div class="signd-process-detail">
        <div class="signd-process-detail__header">
            <h3>{{ process.name || t('integration_signd', 'Signing process') }}</h3>
            <span :class="['signd-badge', `signd-badge--${statusClass}`]">
                {{ statusLabel }}
            </span>
        </div>

        <div class="signd-process-detail__info">
            <div class="signd-process-detail__field">
                <strong>{{ t('integration_signd', 'File:') }}</strong>
                <a
                    v-if="fileId"
                    :href="fileLink"
                    class="signd-file-link">
                    {{ fileName }}
                </a>
                <span v-else :class="{ 'signd-file-link--missing': hasFileMetadata }">
                    {{ fileName }}
                </span>
            </div>

            <div class="signd-process-detail__field">
                <strong>{{ t('integration_signd', 'Initiator:') }}</strong>
                {{ initiator }}
            </div>

            <div class="signd-process-detail__field">
                <strong>{{ t('integration_signd', 'Created:') }}</strong>
                {{ formatDate(process.created) }}
            </div>

            <div class="signd-process-detail__field">
                <strong>{{ t('integration_signd', 'Progress:') }}</strong>
                {{ progress }}
            </div>
        </div>

        <!-- Signer lists -->
        <div class="signd-process-detail__signers">
            <SignerList
                :label="t('integration_signd', 'Signed:')"
                :signers="process.signersCompleted || []" />

            <SignerList
                :label="t('integration_signd', 'Rejected:')"
                :signers="process.signersRejected || []"
                variant="rejected" />

            <SignerList
                :label="t('integration_signd', 'Pending:')"
                :signers="process.signersPending || []"
                variant="pending" />
        </div>

        <p v-if="process._finishedPdfPath" class="saved-path">
            {{ process._finishedPdfPath.replace(/^\/[^/]+\/files\//, '/') }}
        </p>
        <ul v-if="process._documents?.length">
            <li v-for="doc in process._documents" :key="doc.documentId" class="saved-path">
                <a v-if="doc.finishedPdfFileId && doc.finishedPdfPath"
                    :href="generateFileLink(doc.finishedPdfFileId, doc.finishedPdfPath, 'openfile=true')">
                    {{ doc.finishedPdfPath.replace(/^\/[^/]+\/files\//, '/') }}
                </a>
                <template v-else-if="doc.finishedPdfDeleted">
                    {{ doc.documentId }} · {{ t('integration_signd', 'Previously saved PDF was deleted.') }}
                    <NcButton v-if="process._canSave" :disabled="saving" @click="onDownload(doc.documentId)">
                        {{ t('integration_signd', 'Save finished PDF') }}
                    </NcButton>
                </template>
            </li>
        </ul>
        <!-- Actions -->
        <NcNoteCard v-if="process._finishedPdfDeleted" type="warning">
            {{ t('integration_signd', 'Previously saved PDF was deleted.') }}
        </NcNoteCard>

        <div class="signd-process-detail__actions">
            <NcButton
                v-if="canDownload"
                variant="primary"
                :disabled="saving"
                @click="onDownload(process.documentId)">
                {{ t('integration_signd', 'Save finished PDF') }}
            </NcButton>

            <a v-if="process._finishedPdfFileId" :href="signedPdfLink" class="signd-pdf-link">
                {{ t('integration_signd', 'Open finished PDF') }}
            </a>

            <NcButton
                v-if="canCancel"
                variant="error"
                :disabled="isCancelling"
                @click="onCancel">
                <template #icon>
                    <NcLoadingIcon v-if="isCancelling" :size="20" />
                </template>
                {{ t('integration_signd', 'Cancel process') }}
            </NcButton>
        </div>

        <NcNoteCard v-if="error" type="error">
            {{ error }}
        </NcNoteCard>

        <NcNoteCard v-if="successMessage" type="success">
            {{ successMessage }}
        </NcNoteCard>
    </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import type { PropType } from 'vue'
import { translate as t } from '@nextcloud/l10n'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import SignerList from '../SignerList.vue'
import { overviewApi, processApi, extractErrorMessage, generateFileLink } from '../../services/api'
import { notifyFileCreated } from '../../services/fileListNotify'
import type { FoundProcess } from '../../services/api'

export default defineComponent({
    name: 'ProcessDetail',

    components: {
        NcButton,
        NcNoteCard,
        NcLoadingIcon,
        SignerList,
    },

    props: {
        process: {
            type: Object as PropType<FoundProcess>,
            required: true,
        },
    },

    emits: ['cancelled', 'refresh'],

    data() {
        return {
            isCancelling: false,
            saving: false,
            error: '',
            successMessage: '',
        }
    },

    computed: {
        statusClass(): string {
            if (this.process.cancelled) return 'error'
            if (this.process.multiTotal) return this.process.multiFinished === this.process.multiTotal ? 'success' : 'pending'
            const pending = this.process.signersPending || []
            const completed = this.process.signersCompleted || []
            const rejected = this.process.signersRejected || []
            if (pending.length === 0 && (completed.length > 0 || rejected.length > 0)) return 'success'
            return 'pending'
        },

        statusLabel(): string {
            if (this.process.cancelled) return t('integration_signd', 'Cancelled')
            if (this.process.multiTotal) return this.statusClass === 'success' ? t('integration_signd', 'Completed') : t('integration_signd', 'Pending')
            const pending = this.process.signersPending || []
            const completed = this.process.signersCompleted || []
            const rejected = this.process.signersRejected || []
            if (pending.length === 0 && (completed.length > 0 || rejected.length > 0)) return t('integration_signd', 'Completed')
            return t('integration_signd', 'Pending')
        },

        fileId(): string {
            const meta = this.process.apiClientMetaData?.applicationMetaData
            if (!meta?.ncFileId || meta._ncFileExists === false) return ''
            return meta.ncFileId
        },

        hasFileMetadata(): boolean {
            return !!this.process.apiClientMetaData?.applicationMetaData?.ncFileId
        },

        fileName(): string {
            return this.process.apiClientMetaData?.applicationMetaData?.ncFileName
                || this.process.filename
                || '—'
        },

        fileLink(): string {
            if (!this.fileId) return ''
            const ncFilePath = this.process.apiClientMetaData?.applicationMetaData?.ncFilePath
            return generateFileLink(this.fileId, ncFilePath)
        },

        initiator(): string {
            return this.process.apiClientMetaData?.applicationMetaData?.ncUserId || '—'
        },

        progress(): string {
            if (this.process.multiTotal) return [this.process.multiFinished || 0, this.process.multiTotal].join(' / ')
            const completed = this.process.signersCompleted?.length || 0
            const rejected = this.process.signersRejected?.length || 0
            const pending = this.process.signersPending?.length || 0
            const total = completed + rejected + pending
            if (total === 0) return '—'
            return `${completed} / ${rejected} / ${total}`
        },

        signedPdfLink(): string {
            return generateFileLink(this.process._finishedPdfFileId!, this.process._finishedPdfPath, 'openfile=true')
        },

        canDownload(): boolean {
            if (!this.process.documentId || this.process._canSave === false) return false
            if (this.process.cancelled) return false
            if (this.process._finishedPdfPath) return false
            const pending = this.process.signersPending || []
            const completed = this.process.signersCompleted || []
            const rejected = this.process.signersRejected || []
            return pending.length === 0 && (completed.length > 0 || rejected.length > 0)
        },

        canCancel(): boolean {
            if (!this.process.documentId) return false
            if (this.process.cancelled) return false
            const pending = this.process.signersPending || []
            return pending.length > 0
        },
    },

    methods: {
        t,
        generateFileLink,

        formatDate(dateStr?: string): string {
            if (!dateStr) return '—'
            try {
                return new Date(dateStr).toLocaleString()
            } catch {
                return dateStr
            }
        },

        async onDownload(documentId?: string | null) {
            if (!documentId || this.saving) return
            this.saving = true
            this.error = ''
            this.successMessage = ''

            try {
                const result = await processApi.download(documentId)
                notifyFileCreated(result)
                this.successMessage = t('integration_signd', 'Saved to {path}', { path: result.path.replace(/^\/[^/]+\/files\//, '/') })
                this.$emit('refresh')
            } catch (e) {
                this.error = extractErrorMessage(e, t('integration_signd', 'Failed to save finished PDF.'))
            } finally {
                this.saving = false
            }
        },

        async onCancel() {
            if (!this.process.documentId) return
            this.isCancelling = true
            this.error = ''
            this.successMessage = ''

            try {
                await overviewApi.cancel(this.process.documentId)
                this.successMessage = t('integration_signd', 'Process cancelled.')
                this.$emit('cancelled')
            } catch (e) {
                this.error = extractErrorMessage(e, t('integration_signd', 'Failed to cancel process.'))
            } finally {
                this.isCancelling = false
            }
        },
    },
})
</script>

<style lang="scss" scoped>
.saved-path { overflow-wrap: anywhere; margin-bottom: 8px; }
.signd-process-detail {
    padding: 12px;

    &__header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 16px;

        h3 {
            margin: 0;
            font-size: 16px;
        }
    }

    &__info {
        margin-bottom: 16px;
    }

    &__field {
        margin-bottom: 6px;
        font-size: 14px;

        strong {
            margin-right: 4px;
        }
    }

    &__signers {
        margin-bottom: 16px;
    }

    &__actions {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
        margin-bottom: 12px;
    }
}

.signd-badge {
    font-size: 12px;
    padding: 2px 8px;
    border-radius: 10px;
    font-weight: 600;

    &--success {
        background: var(--color-success);
        color: white;
    }

    &--error {
        background: var(--color-error);
        color: white;
    }

    &--pending {
        background: var(--color-warning);
        color: var(--color-warning-text);
    }
}

.signd-file-link {
    color: var(--color-primary-element);
    text-decoration: none;

    &:hover {
        text-decoration: underline;
    }

    &--missing {
        color: var(--color-text-maxcontrast);
    }
}

.signd-pdf-link {
    font-size: 12px;
    color: var(--color-primary-element);
    text-decoration: none;

    &:hover {
        text-decoration: underline;
    }
}
</style>
