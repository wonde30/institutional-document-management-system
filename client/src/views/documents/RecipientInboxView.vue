<script setup lang="ts">
import { ref, onMounted, computed } from 'vue'
import { useRouter } from 'vue-router'
import { distributionsApi } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import type { InboxDistributionItem, PaginationMeta } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseAlert from '@/components/ui/BaseAlert.vue'
import Pagination from '@/components/Pagination.vue'
import { formatDate } from '@/utils/formatters'
import { Inbox, Building2, User as UserIcon, CheckCheck, ExternalLink, Copy, Mail } from 'lucide-vue-next'

const router = useRouter()
const authStore = useAuthStore()
const toast = useToast()

const items = ref<InboxDistributionItem[]>([])
const isLoading = ref(false)
const errorMessage = ref<string | null>(null)
const scope = ref<'all' | 'unit' | 'personal'>('all')
const typeFilter = ref<'' | 'to' | 'cc'>('')
const acknowledgingId = ref<number | null>(null)

const pagination = ref<PaginationMeta>({
  current_page: 1,
  last_page: 1,
  total: 0,
})

const activeUnitName = computed(() => authStore.user?.active_unit?.name || null)

function statusBadgeClass(status: string): string {
  switch (status) {
    case 'acknowledged':
      return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300'
    case 'read':
      return 'bg-sky-100 text-sky-800 dark:bg-sky-950/40 dark:text-sky-300'
    case 'delivered':
      return 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-300'
    default:
      return 'bg-amber-100 text-amber-800 dark:bg-amber-950/40 dark:text-amber-300'
  }
}

async function loadInbox(page = 1) {
  isLoading.value = true
  errorMessage.value = null
  try {
    const res = await distributionsApi.inbox({
      page,
      scope: scope.value,
      type: typeFilter.value || undefined,
    })
    items.value = (res.data as any).data || []
    if ((res.data as any).meta) {
      pagination.value = (res.data as any).meta
    }
  } catch (err: any) {
    errorMessage.value = err.response?.data?.message || 'Failed to load document inbox.'
    items.value = []
  } finally {
    isLoading.value = false
  }
}

async function handleAcknowledge(item: InboxDistributionItem) {
  if (!item.document) return
  acknowledgingId.value = item.id
  try {
    await distributionsApi.acknowledge(item.document.id, item.id)
    toast.success('Document receipt acknowledged.')
    await loadInbox(pagination.value.current_page)
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Failed to acknowledge receipt.')
  } finally {
    acknowledgingId.value = null
  }
}

function setScope(nextScope: 'all' | 'unit' | 'personal') {
  scope.value = nextScope
  loadInbox(1)
}

function setTypeFilter(nextType: '' | 'to' | 'cc') {
  typeFilter.value = nextType
  loadInbox(1)
}

onMounted(() => loadInbox(1))
</script>

<template>
  <div class="space-y-5">
    <PageHeader
      title="Document Inbox"
      subtitle="Official documents and informational copies (ግልባጭ) automatically distributed to your unit or personal inbox."
    />

    <BaseAlert v-if="errorMessage" variant="danger" dismissible @dismiss="errorMessage = null">
      {{ errorMessage }}
    </BaseAlert>

    <!-- Filter Controls -->
    <div class="bg-surface border border-hairline rounded-xl p-3 flex flex-wrap items-center justify-between gap-3">
      <div class="inline-flex rounded-lg border border-hairline overflow-hidden text-xs">
        <button
          type="button"
          class="px-3 py-1.5 font-semibold transition-colors flex items-center gap-1.5"
          :class="scope === 'all' ? 'bg-primary text-white' : 'bg-surface text-ink-secondary hover:bg-surface-hover'"
          @click="setScope('all')"
        >
          <Inbox class="w-3.5 h-3.5" />
          All Received
        </button>
        <button
          type="button"
          class="px-3 py-1.5 font-semibold transition-colors flex items-center gap-1.5"
          :class="scope === 'unit' ? 'bg-primary text-white' : 'bg-surface text-ink-secondary hover:bg-surface-hover'"
          @click="setScope('unit')"
        >
          <Building2 class="w-3.5 h-3.5" />
          Unit Inbox
          <span v-if="activeUnitName" class="text-[10px] opacity-80">({{ activeUnitName }})</span>
        </button>
        <button
          type="button"
          class="px-3 py-1.5 font-semibold transition-colors flex items-center gap-1.5"
          :class="scope === 'personal' ? 'bg-primary text-white' : 'bg-surface text-ink-secondary hover:bg-surface-hover'"
          @click="setScope('personal')"
        >
          <UserIcon class="w-3.5 h-3.5" />
          Personal Inbox
        </button>
      </div>

      <div class="inline-flex rounded-lg border border-hairline overflow-hidden text-xs">
        <button
          type="button"
          class="px-3 py-1.5 font-medium transition-colors"
          :class="typeFilter === '' ? 'bg-surface-hover text-ink font-semibold' : 'bg-surface text-ink-muted'"
          @click="setTypeFilter('')"
        >
          All Types
        </button>
        <button
          type="button"
          class="px-3 py-1.5 font-medium transition-colors flex items-center gap-1"
          :class="typeFilter === 'to' ? 'bg-primary/10 text-primary font-semibold' : 'bg-surface text-ink-muted'"
          @click="setTypeFilter('to')"
        >
          <Mail class="w-3 h-3" />
          Primary (ለ)
        </button>
        <button
          type="button"
          class="px-3 py-1.5 font-medium transition-colors flex items-center gap-1"
          :class="typeFilter === 'cc' ? 'bg-amber-500/10 text-amber-700 dark:text-amber-400 font-semibold' : 'bg-surface text-ink-muted'"
          @click="setTypeFilter('cc')"
        >
          <Copy class="w-3 h-3" />
          CC (ግልባጭ)
        </button>
      </div>
    </div>

    <!-- Inbox List -->
    <div class="bg-surface border border-hairline rounded-xl overflow-hidden">
      <div v-if="isLoading" class="p-8 text-center text-xs text-ink-faint">
        Loading distributed documents...
      </div>

      <div v-else-if="items.length === 0" class="p-10 text-center space-y-2">
        <Inbox class="w-8 h-8 text-ink-faint mx-auto" />
        <div class="text-sm font-semibold text-ink-secondary">No distributed documents</div>
        <div class="text-xs text-ink-faint">
          Issued documents addressed to you (ለ) or copied to you (ግልባጭ) will appear here automatically.
        </div>
      </div>

      <div v-else class="divide-y divide-hairline">
        <div
          v-for="item in items"
          :key="item.id"
          class="p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 hover:bg-surface-hover/50 transition-colors"
        >
          <div class="space-y-1 min-w-0">
            <div class="flex items-center gap-2 flex-wrap">
              <span
                class="px-2 py-0.5 rounded text-[11px] font-bold"
                :class="item.distribution_type === 'to' ? 'bg-primary/10 text-primary' : 'bg-amber-500/10 text-amber-700 dark:text-amber-400'"
              >
                {{ item.distribution_type === 'to' ? 'ለ (Primary)' : 'ግልባጭ (CC)' }}
              </span>
              <span class="font-mono text-xs text-ink-muted">
                {{ item.document?.reference_number }}
              </span>
              <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold capitalize" :class="statusBadgeClass(item.status)">
                {{ item.status }}
              </span>
              <span v-if="item.version_number" class="text-[11px] text-ink-faint">
                v{{ item.version_number }}
              </span>
            </div>

            <div
              class="text-sm font-semibold text-ink hover:text-primary cursor-pointer truncate"
              @click="item.document && router.push(`/documents/${item.document.id}`)"
            >
              {{ item.document?.title || 'Untitled Document' }}
            </div>

            <div class="text-xs text-ink-muted flex flex-wrap gap-x-3 gap-y-0.5">
              <span v-if="item.document?.owner_unit">From: {{ item.document.owner_unit.name }}</span>
              <span v-if="item.party?.unit">To Unit: {{ item.party.unit.name }}</span>
              <span v-else-if="item.party?.user">To User: {{ item.party.user.name }}</span>
              <span v-if="item.issued_at">Issued: {{ formatDate(item.issued_at) }}</span>
              <span v-if="item.read_at">Read: {{ formatDate(item.read_at) }}</span>
              <span v-if="item.acknowledged_at">Acknowledged: {{ formatDate(item.acknowledged_at) }}</span>
            </div>
          </div>

          <div class="flex items-center gap-2 shrink-0">
            <BaseButton
              v-if="item.status !== 'acknowledged'"
              variant="outline"
              size="sm"
              :loading="acknowledgingId === item.id"
              @click="handleAcknowledge(item)"
            >
              <CheckCheck class="w-3.5 h-3.5 mr-1" />
              Acknowledge
            </BaseButton>
            <BaseButton
              v-if="item.document"
              variant="primary"
              size="sm"
              @click="router.push(`/documents/${item.document.id}`)"
            >
              <ExternalLink class="w-3.5 h-3.5 mr-1" />
              Open
            </BaseButton>
          </div>
        </div>
      </div>
    </div>

    <Pagination
      v-if="pagination.last_page > 1"
      :current-page="pagination.current_page"
      :last-page="pagination.last_page"
      :total="pagination.total"
      @page-change="loadInbox"
    />
  </div>
</template>
