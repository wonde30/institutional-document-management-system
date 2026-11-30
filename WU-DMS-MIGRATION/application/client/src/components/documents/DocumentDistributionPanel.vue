<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { distributionsApi, recipientsApi } from '@/api/client'
import type { DocumentRecipientItem, DocumentDistributionItem, DocumentRecipientPayload } from '@/types'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatDate } from '@/utils/formatters'
import BaseButton from '@/components/ui/BaseButton.vue'
import RecipientSelector from '@/components/letters/RecipientSelector.vue'
import {
  Send,
  AlertCircle,
  RefreshCw,
  Building2,
  User as UserIcon,
  CheckCheck,
  Pencil,
  Save,
  X,
} from 'lucide-vue-next'

interface IssuanceReadiness {
  can_issue: boolean
  already_issued: boolean
  reasons: string[]
  has_open_workflow_tasks: boolean
  workflow_status: string | null
  requires_signature: boolean
  signature_satisfied: boolean
}

const props = defineProps<{
  documentId: number
  latestVersionId?: number | null
  ownerUnitId?: number | null
  lifecycle: string
}>()

const emit = defineEmits<{
  (e: 'issued'): void
}>()

const authStore = useAuthStore()
const toast = useToast()

const recipients = ref<DocumentRecipientItem[]>([])
const distributions = ref<DocumentDistributionItem[]>([])
const issuanceReadiness = ref<IssuanceReadiness | null>(null)
const isLoading = ref(false)
const isIssuing = ref(false)
const acknowledgingId = ref<number | null>(null)
const retryingId = ref<number | null>(null)
const isEditingRecipients = ref(false)
const isSavingRecipients = ref(false)
const draftRecipients = ref<DocumentRecipientPayload[]>([])

const hasIssuePermission = computed(() =>
  authStore.hasPermission('documents.issue') ||
  authStore.hasPermission('correspondence.dispatch') ||
  authStore.hasPermission('system.configure')
)

const hasUpdatePermission = computed(() =>
  authStore.hasPermission('system.configure') ||
  authStore.hasPermission('documents.update')
)

const canEditRecipients = computed(() =>
  props.lifecycle !== 'retired' &&
  props.lifecycle !== 'tombstoned' &&
  !issuanceReadiness.value?.already_issued &&
  distributions.value.length === 0 &&
  hasUpdatePermission.value
)

const showIssueAction = computed(() => {
  return (
    props.lifecycle !== 'retired' &&
    props.lifecycle !== 'tombstoned' &&
    Boolean(props.latestVersionId) &&
    distributions.value.length === 0 &&
    recipients.value.length > 0 &&
    hasIssuePermission.value &&
    !issuanceReadiness.value?.already_issued
  )
})

const isIssueBlocked = computed(() => {
  return Boolean(issuanceReadiness.value && !issuanceReadiness.value.can_issue)
})

const issueBlockedReasons = computed(() => issuanceReadiness.value?.reasons || [])

const canIssue = computed(() => showIssueAction.value && !isIssueBlocked.value && !isIssuing.value)

const currentUserId = computed(() => authStore.user?.id)
const currentUserUnitIds = computed(() =>
  (authStore.user?.available_units || []).map((u) => u.id)
)

function canAcknowledge(dist: DocumentDistributionItem): boolean {
  if (dist.status === 'acknowledged' || dist.status === 'failed' || dist.status === 'pending') {
    return false
  }
  if (!dist.party) return false
  if (dist.party.user_id && dist.party.user_id === currentUserId.value) return true
  if (dist.party.unit_id && currentUserUnitIds.value.includes(dist.party.unit_id)) return true
  return false
}

function statusBadgeClass(status: string): string {
  switch (status) {
    case 'acknowledged':
      return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300'
    case 'read':
      return 'bg-sky-100 text-sky-800 dark:bg-sky-950/40 dark:text-sky-300'
    case 'delivered':
      return 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-300'
    case 'failed':
      return 'bg-red-100 text-red-800 dark:bg-red-950/40 dark:text-red-300'
    default:
      return 'bg-amber-100 text-amber-800 dark:bg-amber-950/40 dark:text-amber-300'
  }
}

async function loadAll() {
  isLoading.value = true
  try {
    const [recRes, distRes] = await Promise.all([
      recipientsApi.list(props.documentId),
      distributionsApi.list(props.documentId, props.latestVersionId ?? undefined),
    ])
    recipients.value = (recRes.data as any)?.data || []
    distributions.value = (distRes.data as any)?.data || []
    issuanceReadiness.value = (distRes.data as any)?.meta?.issuance_readiness ?? null
  } catch (err) {
    console.warn('Failed to load distribution details', err)
  } finally {
    isLoading.value = false
  }
}

async function handleIssue() {
  if (!props.latestVersionId || isIssuing.value || isIssueBlocked.value) return
  isIssuing.value = true
  try {
    await distributionsApi.issue(props.documentId, props.latestVersionId)
    toast.success('Document officially issued and queued for automatic distribution.')
    await loadAll()
    emit('issued')
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Failed to officially issue document.')
    await loadAll()
  } finally {
    isIssuing.value = false
  }
}

async function handleAcknowledge(distId: number) {
  acknowledgingId.value = distId
  try {
    await distributionsApi.acknowledge(props.documentId, distId)
    toast.success('Document receipt acknowledged.')
    await loadAll()
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Failed to acknowledge receipt.')
  } finally {
    acknowledgingId.value = null
  }
}

async function handleRetry(distId: number) {
  retryingId.value = distId
  try {
    await distributionsApi.retry(props.documentId, distId)
    toast.success('Distribution retry queued.')
    await loadAll()
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Failed to retry distribution.')
  } finally {
    retryingId.value = null
  }
}

function startEditRecipients() {
  draftRecipients.value = recipients.value.map((r) => ({
    recipient_type: r.recipient_type,
    unit_id: r.unit_id ?? null,
    user_id: r.user_id ?? null,
    display_name: r.display_name,
  }))
  isEditingRecipients.value = true
}

function cancelEditRecipients() {
  isEditingRecipients.value = false
  draftRecipients.value = []
}

async function saveRecipients() {
  isSavingRecipients.value = true
  try {
    await recipientsApi.sync(props.documentId, draftRecipients.value)
    toast.success('Recipients updated successfully.')
    isEditingRecipients.value = false
    await loadAll()
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Failed to save recipients.')
  } finally {
    isSavingRecipients.value = false
  }
}

onMounted(loadAll)
</script>

<template>
  <div class="bg-surface border border-hairline rounded-xl p-5 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-hairline pb-3">
      <div>
        <h3 class="text-sm font-semibold text-ink flex items-center gap-2">
          <Send class="w-4 h-4 text-primary" />
          <span>Institutional Distribution &amp; CC (ለ / ግልባጭ)</span>
        </h3>
        <p class="text-xs text-ink-muted mt-0.5">
          Structured recipients and post-issuance delivery tracking per document version.
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <BaseButton
          v-if="canEditRecipients && !isEditingRecipients"
          variant="outline"
          size="sm"
          data-testid="edit-recipients-btn"
          @click="startEditRecipients"
        >
          <Pencil class="w-3.5 h-3.5 mr-1.5" />
          {{ recipients.length > 0 ? 'Edit Recipients' : 'Configure Recipients' }}
        </BaseButton>

        <BaseButton
          v-if="showIssueAction && !isEditingRecipients"
          variant="primary"
          size="sm"
          :loading="isIssuing"
          :disabled="!canIssue"
          data-testid="issue-document-btn"
          @click="handleIssue"
        >
          <Send class="w-3.5 h-3.5 mr-1.5" />
          Officially Issue &amp; Distribute
        </BaseButton>
      </div>
    </div>

    <!-- Inline Recipient Editor (Pre-issuance) -->
    <div v-if="isEditingRecipients" class="border border-primary/30 rounded-lg p-4 bg-surface-subtle space-y-3">
      <div class="flex items-center justify-between">
        <span class="text-xs font-semibold text-ink">Configure Primary (ለ) &amp; CC (ግልባጭ) Recipients</span>
        <div class="flex items-center gap-2">
          <BaseButton variant="outline" size="sm" :disabled="isSavingRecipients" @click="cancelEditRecipients">
            <X class="w-3.5 h-3.5 mr-1" />
            Cancel
          </BaseButton>
          <BaseButton variant="primary" size="sm" :loading="isSavingRecipients" @click="saveRecipients">
            <Save class="w-3.5 h-3.5 mr-1" />
            Save Recipients
          </BaseButton>
        </div>
      </div>
      <RecipientSelector v-model="draftRecipients" />
    </div>

    <!-- Issuance Gate Explanation Banner -->
    <div
      v-if="showIssueAction && isIssueBlocked"
      class="rounded-lg border border-amber-300 bg-amber-50 dark:border-amber-800 dark:bg-amber-950/30 p-3 text-xs text-amber-900 dark:text-amber-200 space-y-1"
      data-testid="issuance-blocked-banner"
    >
      <div class="font-semibold flex items-center gap-1.5">
        <AlertCircle class="w-4 h-4 text-amber-600 dark:text-amber-400 shrink-0" />
        <span>Official issuance is currently blocked</span>
      </div>
      <ul class="list-disc pl-5 space-y-0.5">
        <li v-for="(reason, idx) in issueBlockedReasons" :key="idx">{{ reason }}</li>
      </ul>
      <div v-if="issuanceReadiness?.requires_signature" class="pt-1 text-[11px] font-medium">
        Digital signature status:
        <span :class="issuanceReadiness.signature_satisfied ? 'text-emerald-700 dark:text-emerald-300' : 'text-red-700 dark:text-red-300'">
          {{ issuanceReadiness.signature_satisfied ? 'Verified' : 'Pending / Unverified' }}
        </span>
      </div>
    </div>

    <div v-if="isLoading" class="text-xs text-ink-faint py-4 text-center">
      Loading recipients and distribution records...
    </div>

    <template v-else>
      <!-- Configured Recipients (Pre-issuance or Reference) -->
      <div v-if="recipients.length > 0 && distributions.length === 0" class="space-y-2">
        <div class="text-xs font-semibold text-ink-secondary">
          Configured Recipients (Pending Official Issuance)
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
          <div
            v-for="r in recipients"
            :key="r.id"
            class="flex items-center justify-between px-3 py-2 rounded-lg border border-hairline bg-surface-subtle text-xs"
          >
            <div class="flex items-center gap-2 min-w-0">
              <Building2 v-if="r.unit_id" class="w-3.5 h-3.5 text-primary shrink-0" />
              <UserIcon v-else class="w-3.5 h-3.5 text-emerald-600 shrink-0" />
              <span class="font-medium text-ink truncate">{{ r.display_name }}</span>
            </div>
            <span
              class="px-2 py-0.5 rounded text-[11px] font-bold shrink-0"
              :class="r.recipient_type === 'to' ? 'bg-primary/10 text-primary' : 'bg-amber-500/10 text-amber-700 dark:text-amber-400'"
            >
              {{ r.recipient_type === 'to' ? 'ለ (Primary)' : 'ግልባጭ (CC)' }}
            </span>
          </div>
        </div>
      </div>

      <!-- Post-Issuance Delivery Records -->
      <div v-if="distributions.length > 0" class="space-y-2">
        <div class="text-xs font-semibold text-ink-secondary">
          Delivery &amp; Tracking History ({{ distributions.length }})
        </div>
        <div class="divide-y divide-hairline border border-hairline rounded-lg overflow-hidden">
          <div
            v-for="d in distributions"
            :key="d.id"
            class="p-3 bg-surface flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs"
          >
            <div class="space-y-1 min-w-0">
              <div class="flex items-center gap-2 flex-wrap">
                <span
                  class="px-1.5 py-0.5 rounded text-[10px] font-bold"
                  :class="d.distribution_type === 'to' ? 'bg-primary/10 text-primary' : 'bg-amber-500/10 text-amber-700 dark:text-amber-400'"
                >
                  {{ d.distribution_type === 'to' ? 'ለ (Primary)' : 'ግልባጭ (CC)' }}
                </span>
                <span class="font-semibold text-ink truncate">
                  {{ d.party?.unit?.name || d.party?.user?.name || `Party #${d.party?.id}` }}
                </span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold capitalize" :class="statusBadgeClass(d.status)">
                  {{ d.status }}
                </span>
              </div>
              <div class="text-[11px] text-ink-muted flex flex-wrap gap-x-3 gap-y-0.5">
                <span v-if="d.issued_at">Issued: {{ formatDate(d.issued_at) }}</span>
                <span v-if="d.delivered_at">Delivered: {{ formatDate(d.delivered_at) }}</span>
                <span v-if="d.read_at">Read: {{ formatDate(d.read_at) }}</span>
                <span v-if="d.acknowledged_at">Acknowledged: {{ formatDate(d.acknowledged_at) }}</span>
                <span v-if="d.last_error" class="text-red-600">Error: {{ d.last_error }}</span>
              </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
              <BaseButton
                v-if="canAcknowledge(d)"
                variant="outline"
                size="sm"
                :loading="acknowledgingId === d.id"
                @click="handleAcknowledge(d.id)"
              >
                <CheckCheck class="w-3.5 h-3.5 mr-1" />
                Acknowledge
              </BaseButton>
              <BaseButton
                v-if="d.status === 'failed'"
                variant="outline"
                size="sm"
                :loading="retryingId === d.id"
                @click="handleRetry(d.id)"
              >
                <RefreshCw class="w-3.5 h-3.5 mr-1" />
                Retry
              </BaseButton>
            </div>
          </div>
        </div>
      </div>

      <div v-if="recipients.length === 0 && distributions.length === 0" class="text-xs text-ink-faint py-2">
        No structured recipients configured for this document.
      </div>
    </template>
  </div>
</template>
