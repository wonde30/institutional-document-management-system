<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { organizationUnitsApi, usersApi } from '@/api/client'
import type { OrganizationUnit, User, DocumentRecipientPayload } from '@/types'
import { Building2, User as UserIcon, Search, Plus, X, Mail, Copy } from 'lucide-vue-next'

const props = defineProps<{
  modelValue: DocumentRecipientPayload[]
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: DocumentRecipientPayload[]): void
}>()

const units = ref<OrganizationUnit[]>([])
const staff = ref<User[]>([])
const loadingData = ref(false)

// Active picker state
const activeSection = ref<'to' | 'cc'>('to')
const searchKind = ref<'unit' | 'user'>('unit')
const searchQuery = ref('')

const primaryRecipients = computed(() =>
  props.modelValue.filter((r) => r.recipient_type === 'to')
)

const ccRecipients = computed(() =>
  props.modelValue.filter((r) => r.recipient_type === 'cc')
)

function isDuplicate(type: 'to' | 'cc', unitId?: number | null, userId?: number | null): boolean {
  return props.modelValue.some(
    (r) =>
      r.recipient_type === type &&
      ((unitId && r.unit_id === unitId) || (userId && r.user_id === userId))
  )
}

const filteredUnits = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  return units.value
    .filter((u) => u.active !== false)
    .filter(
      (u) =>
        !q ||
        u.name.toLowerCase().includes(q) ||
        u.code.toLowerCase().includes(q)
    )
    .slice(0, 20)
})

const filteredStaff = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  return staff.value
    .filter((u) => u.status === 'active')
    .filter(
      (u) =>
        !q ||
        u.name.toLowerCase().includes(q) ||
        u.email.toLowerCase().includes(q)
    )
    .slice(0, 20)
})

function addUnitRecipient(unit: OrganizationUnit, type: 'to' | 'cc') {
  if (isDuplicate(type, unit.id, null)) return
  const next: DocumentRecipientPayload = {
    recipient_type: type,
    unit_id: unit.id,
    user_id: null,
    display_name: unit.name,
  }
  emit('update:modelValue', [...props.modelValue, next])
}

function addUserRecipient(user: User, type: 'to' | 'cc') {
  if (isDuplicate(type, null, user.id)) return
  const next: DocumentRecipientPayload = {
    recipient_type: type,
    unit_id: null,
    user_id: user.id,
    display_name: user.name,
  }
  emit('update:modelValue', [...props.modelValue, next])
}

function removeRecipient(target: DocumentRecipientPayload) {
  emit(
    'update:modelValue',
    props.modelValue.filter(
      (r) =>
        !(
          r.recipient_type === target.recipient_type &&
          r.unit_id === target.unit_id &&
          r.user_id === target.user_id
        )
    )
  )
}

onMounted(async () => {
  loadingData.value = true
  try {
    const [unitsRes, usersRes] = await Promise.all([
      organizationUnitsApi.list({ per_page: 200 }),
      usersApi.list({ per_page: 200 }),
    ])
    units.value = (unitsRes.data as any).data || []
    staff.value = (usersRes.data as any).data || []
  } catch (e) {
    console.warn('RecipientSelector: failed to load units/users', e)
  } finally {
    loadingData.value = false
  }
})
</script>

<template>
  <div class="space-y-4">
    <!-- Selected Primary (ለ) & CC (ግልባጭ) Summary Cards -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
      <!-- Primary Recipients (ለ) -->
      <div
        class="border rounded-lg p-3 bg-surface-subtle transition-colors"
        :class="activeSection === 'to' ? 'border-primary ring-1 ring-primary/20' : 'border-hairline'"
      >
        <div class="flex items-center justify-between mb-2">
          <div class="flex items-center gap-1.5">
            <Mail class="w-3.5 h-3.5 text-primary" />
            <span class="text-xs font-bold text-ink">Primary Recipients (ለ)</span>
            <span class="text-[11px] px-1.5 py-0.5 rounded bg-primary/10 text-primary font-semibold">
              {{ primaryRecipients.length }}
            </span>
          </div>
          <button
            type="button"
            class="text-[11px] font-semibold px-2 py-0.5 rounded border transition-colors"
            :class="
              activeSection === 'to'
                ? 'bg-primary text-white border-primary'
                : 'border-hairline text-ink-secondary hover:bg-surface-hover'
            "
            @click="activeSection = 'to'"
          >
            + Add to ለ
          </button>
        </div>

        <div v-if="primaryRecipients.length === 0" class="text-[11px] text-ink-faint italic py-2">
          No primary recipient selected yet. Select an office or staff below.
        </div>

        <ul v-else class="space-y-1.5">
          <li
            v-for="r in primaryRecipients"
            :key="`to-${r.unit_id || ''}-${r.user_id || ''}`"
            class="flex items-center justify-between gap-2 px-2.5 py-1.5 rounded bg-surface border border-hairline text-xs"
          >
            <div class="flex items-center gap-1.5 min-w-0">
              <Building2 v-if="r.unit_id" class="w-3.5 h-3.5 text-primary shrink-0" />
              <UserIcon v-else class="w-3.5 h-3.5 text-emerald-600 shrink-0" />
              <span class="truncate font-medium text-ink">{{ r.display_name }}</span>
              <span class="text-[10px] px-1.5 py-0.5 rounded bg-surface-hover text-ink-muted shrink-0">
                {{ r.unit_id ? 'Unit' : 'Staff' }}
              </span>
            </div>
            <button
              type="button"
              class="text-ink-faint hover:text-red-600 p-0.5"
              title="Remove recipient"
              @click="removeRecipient(r)"
            >
              <X class="w-3.5 h-3.5" />
            </button>
          </li>
        </ul>
      </div>

      <!-- CC Recipients (ግልባጭ) -->
      <div
        class="border rounded-lg p-3 bg-surface-subtle transition-colors"
        :class="activeSection === 'cc' ? 'border-amber-600 ring-1 ring-amber-600/20' : 'border-hairline'"
      >
        <div class="flex items-center justify-between mb-2">
          <div class="flex items-center gap-1.5">
            <Copy class="w-3.5 h-3.5 text-amber-600" />
            <span class="text-xs font-bold text-ink">CC Recipients (ግልባጭ)</span>
            <span class="text-[11px] px-1.5 py-0.5 rounded bg-amber-500/10 text-amber-700 dark:text-amber-400 font-semibold">
              {{ ccRecipients.length }}
            </span>
          </div>
          <button
            type="button"
            class="text-[11px] font-semibold px-2 py-0.5 rounded border transition-colors"
            :class="
              activeSection === 'cc'
                ? 'bg-amber-600 text-white border-amber-600'
                : 'border-hairline text-ink-secondary hover:bg-surface-hover'
            "
            @click="activeSection = 'cc'"
          >
            + Add to ግልባጭ
          </button>
        </div>

        <div v-if="ccRecipients.length === 0" class="text-[11px] text-ink-faint italic py-2">
          No CC (ግልባጭ) recipients added. Informational copies will be auto-distributed upon issuance.
        </div>

        <ul v-else class="space-y-1.5">
          <li
            v-for="r in ccRecipients"
            :key="`cc-${r.unit_id || ''}-${r.user_id || ''}`"
            class="flex items-center justify-between gap-2 px-2.5 py-1.5 rounded bg-surface border border-hairline text-xs"
          >
            <div class="flex items-center gap-1.5 min-w-0">
              <Building2 v-if="r.unit_id" class="w-3.5 h-3.5 text-amber-600 shrink-0" />
              <UserIcon v-else class="w-3.5 h-3.5 text-emerald-600 shrink-0" />
              <span class="truncate font-medium text-ink">{{ r.display_name }}</span>
              <span class="text-[10px] px-1.5 py-0.5 rounded bg-surface-hover text-ink-muted shrink-0">
                {{ r.unit_id ? 'Unit' : 'Staff' }}
              </span>
            </div>
            <button
              type="button"
              class="text-ink-faint hover:text-red-600 p-0.5"
              title="Remove CC recipient"
              @click="removeRecipient(r)"
            >
              <X class="w-3.5 h-3.5" />
            </button>
          </li>
        </ul>
      </div>
    </div>

    <!-- Searchable Picker -->
    <div class="border border-hairline rounded-lg p-3 bg-surface space-y-2.5">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="text-xs font-semibold text-ink-secondary">
          Adding to:
          <span
            class="ml-1 px-2 py-0.5 rounded text-[11px] font-bold"
            :class="activeSection === 'to' ? 'bg-primary/10 text-primary' : 'bg-amber-500/10 text-amber-700 dark:text-amber-400'"
          >
            {{ activeSection === 'to' ? 'Primary (ለ)' : 'CC (ግልባጭ)' }}
          </span>
        </div>

        <div class="inline-flex rounded-md border border-hairline overflow-hidden text-xs">
          <button
            type="button"
            class="px-2.5 py-1 flex items-center gap-1 font-medium transition-colors"
            :class="searchKind === 'unit' ? 'bg-primary text-white' : 'bg-surface text-ink-secondary hover:bg-surface-hover'"
            @click="searchKind = 'unit'"
          >
            <Building2 class="w-3 h-3" />
            Units
          </button>
          <button
            type="button"
            class="px-2.5 py-1 flex items-center gap-1 font-medium transition-colors"
            :class="searchKind === 'user' ? 'bg-primary text-white' : 'bg-surface text-ink-secondary hover:bg-surface-hover'"
            @click="searchKind = 'user'"
          >
            <UserIcon class="w-3 h-3" />
            Staff
          </button>
        </div>
      </div>

      <div class="relative">
        <Search class="w-3.5 h-3.5 text-ink-faint absolute left-2.5 top-1/2 -translate-y-1/2" />
        <input
          v-model="searchQuery"
          type="text"
          :placeholder="searchKind === 'unit' ? 'Search organizational units by name or code...' : 'Search active staff by name or email...'"
          class="w-full pl-8 pr-3 py-1.5 text-xs rounded-md border border-hairline bg-surface text-ink focus:outline-none focus:ring-1 focus:ring-primary"
        />
      </div>

      <div class="max-h-44 overflow-y-auto divide-y divide-hairline border border-hairline rounded-md">
        <div v-if="loadingData" class="p-3 text-xs text-ink-faint text-center">
          Loading institutional directory...
        </div>

        <template v-else-if="searchKind === 'unit'">
          <div v-if="filteredUnits.length === 0" class="p-3 text-xs text-ink-faint text-center">
            No matching organizational units found.
          </div>
          <button
            v-for="u in filteredUnits"
            :key="u.id"
            type="button"
            :disabled="isDuplicate(activeSection, u.id, null)"
            class="w-full flex items-center justify-between px-3 py-2 text-left text-xs hover:bg-surface-hover disabled:opacity-45 disabled:cursor-not-allowed transition-colors"
            @click="addUnitRecipient(u, activeSection)"
          >
            <div class="min-w-0">
              <div class="font-medium text-ink truncate">{{ u.name }}</div>
              <div class="text-[11px] text-ink-muted">{{ u.code }}</div>
            </div>
            <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-primary shrink-0 ml-2">
              <Plus class="w-3 h-3" />
              {{ isDuplicate(activeSection, u.id, null) ? 'Added' : 'Add' }}
            </span>
          </button>
        </template>

        <template v-else>
          <div v-if="filteredStaff.length === 0" class="p-3 text-xs text-ink-faint text-center">
            No matching active staff found.
          </div>
          <button
            v-for="s in filteredStaff"
            :key="s.id"
            type="button"
            :disabled="isDuplicate(activeSection, null, s.id)"
            class="w-full flex items-center justify-between px-3 py-2 text-left text-xs hover:bg-surface-hover disabled:opacity-45 disabled:cursor-not-allowed transition-colors"
            @click="addUserRecipient(s, activeSection)"
          >
            <div class="min-w-0">
              <div class="font-medium text-ink truncate">{{ s.name }}</div>
              <div class="text-[11px] text-ink-muted">{{ s.email }}</div>
            </div>
            <span class="inline-flex items-center gap-1 text-[11px] font-semibold text-primary shrink-0 ml-2">
              <Plus class="w-3 h-3" />
              {{ isDuplicate(activeSection, null, s.id) ? 'Added' : 'Add' }}
            </span>
          </button>
        </template>
      </div>
    </div>
  </div>
</template>
