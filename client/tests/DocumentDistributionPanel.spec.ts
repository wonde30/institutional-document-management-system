import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import DocumentDistributionPanel from '@/components/documents/DocumentDistributionPanel.vue'
import { useAuthStore } from '@/stores/auth'

const mockRecipientsList = vi.fn()
const mockDistributionsList = vi.fn()
const mockDistributionsIssue = vi.fn()

vi.mock('@/api/client', () => ({
  recipientsApi: {
    list: (...args: any[]) => mockRecipientsList(...args),
  },
  distributionsApi: {
    list: (...args: any[]) => mockDistributionsList(...args),
    issue: (...args: any[]) => mockDistributionsIssue(...args),
    acknowledge: vi.fn(),
    retry: vi.fn(),
  },
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
    warning: vi.fn(),
  }),
}))

describe('DocumentDistributionPanel.vue (L-2 Issuance Readiness)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    const authStore = useAuthStore()
    authStore.user = {
      id: 1,
      name: 'Issuer',
      email: 'issuer@wu.edu.et',
      status: 'active',
      permissions: ['documents.issue'],
      available_units: [{ id: 10, code: 'U10', name: 'Unit 10' }],
    } as any

    mockRecipientsList.mockResolvedValue({
      data: {
        success: true,
        data: [
          {
            id: 1,
            document_id: 100,
            recipient_type: 'to',
            unit_id: 20,
            user_id: null,
            display_name: 'Receiving Unit',
            sort_order: 0,
          },
        ],
      },
    })
  })

  it('disables issuance and displays explanation when workflow tasks are open or signature is pending', async () => {
    mockDistributionsList.mockResolvedValue({
      data: {
        success: true,
        data: [],
        meta: {
          issuance_readiness: {
            can_issue: false,
            already_issued: false,
            reasons: [
              'Cannot issue document: the approval workflow is still incomplete (open tasks remain).',
              'Cannot issue document: a verified digital signature is required before issuance.',
            ],
            has_open_workflow_tasks: true,
            workflow_status: 'in_progress',
            requires_signature: true,
            signature_satisfied: false,
          },
        },
      },
    })

    const wrapper = mount(DocumentDistributionPanel, {
      props: {
        documentId: 100,
        latestVersionId: 200,
        ownerUnitId: 10,
        lifecycle: 'draft',
      },
    })

    await flushPromises()

    const issueBtn = wrapper.find('[data-testid="issue-document-btn"]')
    expect(issueBtn.exists()).toBe(true)
    expect((issueBtn.element as HTMLButtonElement).disabled).toBe(true)

    const banner = wrapper.find('[data-testid="issuance-blocked-banner"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain('open tasks remain')
    expect(banner.text()).toContain('Pending / Unverified')

    await issueBtn.trigger('click')
    expect(mockDistributionsIssue).not.toHaveBeenCalled()
  })

  it('enables issuance when readiness passes and refreshes panel after issuance', async () => {
    mockDistributionsList
      .mockResolvedValueOnce({
        data: {
          success: true,
          data: [],
          meta: {
            issuance_readiness: {
              can_issue: true,
              already_issued: false,
              reasons: [],
              has_open_workflow_tasks: false,
              workflow_status: 'approved',
              requires_signature: false,
              signature_satisfied: true,
            },
          },
        },
      })
      .mockResolvedValueOnce({
        data: {
          success: true,
          data: [
            {
              id: 55,
              document_version_id: 200,
              distribution_type: 'to',
              status: 'delivered',
              issued_at: '2026-11-27T08:00:00Z',
              party: { id: 1, unit_id: 20, user_id: null, unit: { id: 20, code: 'U20', name: 'Receiving Unit' }, user: null },
            },
          ],
          meta: {
            issuance_readiness: {
              can_issue: false,
              already_issued: true,
              reasons: [],
              has_open_workflow_tasks: false,
              workflow_status: 'approved',
              requires_signature: false,
              signature_satisfied: true,
            },
          },
        },
      })

    mockDistributionsIssue.mockResolvedValue({ data: { success: true } })

    const wrapper = mount(DocumentDistributionPanel, {
      props: {
        documentId: 100,
        latestVersionId: 200,
        ownerUnitId: 10,
        lifecycle: 'draft',
      },
    })

    await flushPromises()

    const issueBtn = wrapper.find('[data-testid="issue-document-btn"]')
    expect(issueBtn.exists()).toBe(true)
    expect((issueBtn.element as HTMLButtonElement).disabled).toBe(false)
    expect(wrapper.find('[data-testid="issuance-blocked-banner"]').exists()).toBe(false)

    await issueBtn.trigger('click')
    await flushPromises()

    expect(mockDistributionsIssue).toHaveBeenCalledTimes(1)
    expect(mockDistributionsIssue).toHaveBeenCalledWith(100, 200)
    expect(wrapper.emitted('issued')).toBeTruthy()
    expect(wrapper.text()).toContain('Delivery & Tracking History (1)')
  })
})
