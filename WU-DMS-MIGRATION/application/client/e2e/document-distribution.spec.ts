import { test, expect, type Page } from '@playwright/test'

/**
 * WU-DMS Document Distribution & Forwarding Browser Verification (Live Laravel + MySQL E2E)
 *
 * Targets isolated wu_dms_e2e database via :8001 / :5173.
 * Exercises actual UI interactions and verifies resulting backend state.
 */

async function settle(page: Page): Promise<void> {
  await page.waitForLoadState('domcontentloaded')
  await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {})
}

async function browserLogin(page: Page, email: string, password: string): Promise<void> {
  await page.goto('/login')
  await page.locator('input[type="email"]').waitFor({ state: 'visible', timeout: 20000 })
  await page.fill('input[type="email"]', email)
  await page.fill('input[type="password"]', password)
  await page.click('button[type="submit"]')
  await page.waitForURL('**/dashboard', { timeout: 20000 })
  await settle(page)
}

async function apiJson<T = any>(
  page: Page,
  method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE',
  path: string,
  body?: Record<string, unknown>
): Promise<{ status: number; data: T }> {
  return page.evaluate(
    async ({ method: m, path: p, body: b }) => {
      const getCookie = (name: string): string => {
        const match = document.cookie
          .split('; ')
          .find((row) => row.startsWith(`${name}=`))
        return match ? decodeURIComponent(match.split('=').slice(1).join('=')) : ''
      }

      if (m !== 'GET') {
        await fetch('/sanctum/csrf-cookie', { credentials: 'include' })
      }

      const headers: Record<string, string> = {
        Accept: 'application/json',
      }
      if (m !== 'GET') {
        headers['X-XSRF-TOKEN'] = getCookie('XSRF-TOKEN')
        if (b !== undefined) {
          headers['Content-Type'] = 'application/json'
        }
      }

      const res = await fetch(`/api/v1${p}`, {
        method: m,
        credentials: 'include',
        headers,
        body: b !== undefined ? JSON.stringify(b) : undefined,
      })

      let parsed: any = null
      try {
        parsed = await res.json()
      } catch {
        parsed = null
      }
      return { status: res.status, data: parsed }
    },
    { method, path, body }
  )
}

test.describe.serial('Document Distribution & Forwarding E2E (Real API)', () => {
  const tag = `${Date.now()}_${Math.floor(Math.random() * 1000)}`
  const password = 'Password123!'

  let unitIssuingId = 0
  let unitPrimaryId = 0
  let unitCcId = 0
  let unitForwardTargetId = 0
  let unitInactiveId = 0

  let unitPrimaryName = ''
  let unitCcName = ''

  let approverEmail = `dist.approver.${tag}@wu.edu.et`
  let primaryUserEmail = `dist.primary.${tag}@wu.edu.et`
  let ccUserEmail = `dist.cc.${tag}@wu.edu.et`
  let unrelatedUserEmail = `dist.unrel.${tag}@wu.edu.et`

  let categoryId = 0
  let confidentialityId = 0
  let docId = 0
  let versionId = 0

  test('1. Setup units, users, and governed document; verify recipient config, duplicate/inactive rejection, and blocked issuance', async ({
    browser,
  }) => {
    const adminCtx = await browser.newContext({ storageState: 'test-results/.auth/admin.json' })
    const adminPage = await adminCtx.newPage()
    await adminPage.goto('/dashboard')
    await settle(adminPage)

    // Resolve unit types, metadata, and workflow definition
    const unitTypesRes = await apiJson(adminPage, 'GET', '/unit-types')
    const unitTypeId = unitTypesRes.data.data[0].id

    const metaRes = await apiJson(adminPage, 'GET', '/metadata/all')
    const categories = metaRes.data.data.document_categories
    const internalConf = metaRes.data.data.confidentiality_levels.find((c: any) => c.code === 'internal')
    confidentialityId = internalConf.id

    // Ensure a governed category with an active workflow definition
    const wfRes = await apiJson(adminPage, 'GET', '/workflows/definitions')
    const stdWf = wfRes.data.data.find((w: any) => w.code === 'standard_doc_approval') || wfRes.data.data[0]
    categoryId = stdWf?.document_category_id || categories[0].id

    // Create 4 active units + 1 inactive unit
    const mkUnit = async (code: string, name: string, active = true) => {
      const r = await apiJson(adminPage, 'POST', '/organization-units', {
        unit_type_id: unitTypeId,
        code,
        name,
        active,
      })
      expect(r.status).toBe(201)
      return r.data.data
    }

    const uIss = await mkUnit(`E2E_ISS_${tag}`, `E2E Issuing ${tag}`)
    const uPri = await mkUnit(`E2E_PRI_${tag}`, `E2E Primary ${tag}`)
    const uCc = await mkUnit(`E2E_CC_${tag}`, `E2E CC ${tag}`)
    const uFwd = await mkUnit(`E2E_FWD_${tag}`, `E2E Forward Target ${tag}`)
    const uInact = await mkUnit(`E2E_INA_${tag}`, `E2E Inactive ${tag}`, false)

    unitIssuingId = uIss.id
    unitPrimaryId = uPri.id
    unitCcId = uCc.id
    unitForwardTargetId = uFwd.id
    unitInactiveId = uInact.id
    unitPrimaryName = uPri.name
    unitCcName = uCc.name

    // Resolve role IDs
    const rolesRes = await apiJson(adminPage, 'GET', '/roles')
    const deptHeadRole = rolesRes.data.data.find((r: any) => r.code === 'department_head')
    const staffRole = rolesRes.data.data.find((r: any) => r.code === 'staff') || deptHeadRole

    const mkUser = async (name: string, email: string, unitId: number, roleId: number) => {
      const uRes = await apiJson(adminPage, 'POST', '/users', {
        name,
        email,
        password,
        status: 'active',
        unit_id: unitId,
      })
      expect(uRes.status).toBe(201)
      const userId = uRes.data.data.id

      const scopeRes = await apiJson(adminPage, 'POST', '/user-roles', {
        user_id: userId,
        role_id: roleId,
        scope_kind: 'unit',
        unit_id: unitId,
      })
      expect([200, 201]).toContain(scopeRes.status)
      return userId
    }

    await mkUser(`Approver ${tag}`, approverEmail, unitIssuingId, deptHeadRole.id)
    await mkUser(`Primary User ${tag}`, primaryUserEmail, unitPrimaryId, deptHeadRole.id)
    await mkUser(`CC User ${tag}`, ccUserEmail, unitCcId, staffRole.id)
    await mkUser(`Unrelated User ${tag}`, unrelatedUserEmail, unitForwardTargetId, deptHeadRole.id)

    // Create a draft document via UI (/documents/create -> Physical / Digital Scan Intake tab)
    await adminPage.goto('/documents/create')
    await settle(adminPage)
    await adminPage.locator('button', { hasText: 'Physical / Digital Scan Intake' }).click()
    await adminPage.locator('input[placeholder*="Wollo University Senate" i]').fill(`E2E Distribution Doc ${tag}`)
    // Select category, confidentiality, owner unit
    const selects = adminPage.locator('select')
    await selects.nth(0).selectOption(String(categoryId))
    await selects.nth(1).selectOption(String(confidentialityId))
    await selects.nth(2).selectOption(String(unitIssuingId))

    await adminPage.locator('input[type="file"]').first().setInputFiles({
      name: `e2e-dist-${tag}.pdf`,
      mimeType: 'application/pdf',
      buffer: Buffer.from(
        '%PDF-1.4\n1 0 obj\n<</Type /Catalog /Pages 2 0 R>>\nendobj\n' +
          '2 0 obj\n<</Type /Pages /Kids [3 0 R] /Count 1>>\nendobj\n' +
          '3 0 obj\n<</Type /Page /Parent 2 0 R /MediaBox [0 0 612 792]>>\nendobj\n' +
          'xref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \n0000000115 00000 n \n' +
          'trailer\n<</Size 4 /Root 1 0 R>>\nstartxref\n190\n%%EOF'
      ),
    })

    await adminPage.locator('button[type="submit"]').first().click()
    await adminPage.waitForURL(/\/documents\/\d+/, { timeout: 20000 })
    await settle(adminPage)

    docId = Number(adminPage.url().match(/\/documents\/(\d+)/)?.[1])
    expect(docId).toBeGreaterThan(0)

    const docRes = await apiJson(adminPage, 'GET', `/documents/${docId}`)
    versionId = docRes.data.data.versions[0].id

    // Configure Primary (ለ) and CC (ግልባጭ) recipients via DocumentDistributionPanel inline editor
    await adminPage.getByTestId('edit-recipients-btn').click()
    await adminPage.locator('input[placeholder*="Search" i]').last().fill(unitPrimaryName)
    await adminPage.getByRole('button', { name: new RegExp(unitPrimaryName) }).first().click()

    // Switch to CC section and add CC unit
    await adminPage.getByRole('button', { name: /\+ Add to ግልባጭ/i }).click()
    await adminPage.locator('input[placeholder*="Search" i]').last().fill(unitCcName)
    await adminPage.getByRole('button', { name: new RegExp(unitCcName) }).first().click()

    await adminPage.getByRole('button', { name: /Save Recipients/i }).click()
    await settle(adminPage)

    await expect(adminPage.locator('body')).toContainText(unitPrimaryName)
    await expect(adminPage.locator('body')).toContainText(unitCcName)

    // Verify duplicate recipients are rejected by backend
    const dupRes = await apiJson(adminPage, 'POST', `/documents/${docId}/recipients`, {
      recipients: [
        { recipient_type: 'to', unit_id: unitPrimaryId },
        { recipient_type: 'to', unit_id: unitPrimaryId },
      ],
    })
    expect(dupRes.status).toBe(422)

    // Verify inactive unit recipient is rejected by backend
    const inactRes = await apiJson(adminPage, 'POST', `/documents/${docId}/recipients`, {
      recipients: [{ recipient_type: 'to', unit_id: unitInactiveId }],
    })
    expect(inactRes.status).toBe(422)

    // Start approval workflow if not auto-started, then verify issuance is BLOCKED while open task exists
    const wfCheck = await apiJson(adminPage, 'GET', `/documents/${docId}`)
    if (!wfCheck.data.data.workflow_instances?.length && stdWf) {
      await apiJson(adminPage, 'POST', '/workflows/instances', {
        workflow_definition_id: stdWf.id,
        document_version_id: versionId,
      })
      await adminPage.reload()
      await settle(adminPage)
    }

    await expect(adminPage.getByTestId('issuance-blocked-banner')).toBeVisible()
    await expect(adminPage.getByTestId('issue-document-btn')).toBeDisabled()

    const blockedIssue = await apiJson(adminPage, 'POST', `/documents/${docId}/versions/${versionId}/issue`)
    expect(blockedIssue.status).toBe(422)

    await adminCtx.close()
  })

  test('2. Approver completes workflow -> Admin issues & distributes -> Primary & CC verify inbox, read/ack, and forwarding', async ({
    browser,
  }) => {
    // A. Advance workflow: submit (as admin/author if initial state is draft) then approve (as approver)
    const adminWfCtx = await browser.newContext({ storageState: 'test-results/.auth/admin.json' })
    const adminWfPage = await adminWfCtx.newPage()
    await adminWfPage.goto('/dashboard')
    await settle(adminWfPage)
    const adminTasksRes = await apiJson(adminWfPage, 'GET', '/workflows/tasks?scope=all&status=open&per_page=100')
    const initialTask = (adminTasksRes.data.data || []).find(
      (t: any) => t.instance?.document_version_id === versionId || t.instance?.document_version?.document_id === docId
    )
    if (initialTask && initialTask.state?.code === 'draft') {
      const subRes = await apiJson(adminWfPage, 'POST', `/workflows/tasks/${initialTask.id}/decide`, {
        decision: 'submit',
        reason: 'Submitting for approval',
      })
      expect([200, 202]).toContain(subRes.status)
    }
    await adminWfCtx.close()

    const appCtx = await browser.newContext()
    const appPage = await appCtx.newPage()
    await browserLogin(appPage, approverEmail, password)

    for (let step = 0; step < 3; step++) {
      const tasksRes = await apiJson(appPage, 'GET', '/workflows/tasks?scope=office&status=open&per_page=100')
      const openTask = (tasksRes.data.data || []).find(
        (t: any) => t.instance?.document_version_id === versionId || t.instance?.document_version?.document_id === docId
      )
      if (!openTask) break

      const action = openTask.state?.code === 'draft' ? 'submit' : 'approve'
      let decideRes = await apiJson(appPage, 'POST', `/workflows/tasks/${openTask.id}/decide`, {
        decision: action,
        reason: 'Approved for official distribution',
      })
      if (decideRes.status === 422 && action !== 'start_review') {
        decideRes = await apiJson(appPage, 'POST', `/workflows/tasks/${openTask.id}/decide`, {
          decision: 'start_review',
          reason: 'Starting review',
        })
      }
      expect([200, 202]).toContain(decideRes.status)
    }
    await appCtx.close()

    // B. Admin issues document via UI button in DocumentDistributionPanel
    const adminCtx = await browser.newContext({ storageState: 'test-results/.auth/admin.json' })
    const adminPage = await adminCtx.newPage()
    await adminPage.goto(`/documents/${docId}`)
    await settle(adminPage)

    await expect(adminPage.getByTestId('issue-document-btn')).toBeEnabled()
    await adminPage.getByTestId('issue-document-btn').click()
    await settle(adminPage)

    await expect(adminPage.locator('body')).toContainText(/Delivery & Tracking History/i)
    await adminCtx.close()

    // C. Primary recipient logs in -> sees document in /inbox -> opens (marks read) -> acknowledges -> forwards
    const priCtx = await browser.newContext()
    const priPage = await priCtx.newPage()
    await browserLogin(priPage, primaryUserEmail, password)

    await priPage.goto('/inbox')
    await settle(priPage)
    await expect(priPage.locator('body')).toContainText(`E2E Distribution Doc ${tag}`)
    await expect(priPage.locator('body')).toContainText('ለ (Primary)')

    // Open document -> marks distribution as read
    await priPage.getByRole('button', { name: /Open/i }).first().click()
    await priPage.waitForURL(`**/documents/${docId}`, { timeout: 15000 })
    await settle(priPage)

    // Acknowledge from DocumentDistributionPanel
    await priPage.getByRole('button', { name: /Acknowledge/i }).first().click()
    await settle(priPage)
    await expect(priPage.locator('body')).toContainText(/acknowledged/i)

    // Legitimate forwarding from received unit
    const fwdRes = await apiJson(priPage, 'POST', `/documents/${docId}/movements`, {
      from_unit_id: unitPrimaryId,
      to_unit_id: unitForwardTargetId,
      instruction: 'Forwarded from primary receiving unit',
    })
    expect(fwdRes.status).toBe(201)
    await priCtx.close()

    // D. CC recipient logs in -> sees CC in /inbox -> has NO approval task -> can view document
    const ccCtx = await browser.newContext()
    const ccPage = await ccCtx.newPage()
    await browserLogin(ccPage, ccUserEmail, password)

    await ccPage.goto('/inbox')
    await settle(ccPage)
    await expect(ccPage.locator('body')).toContainText(`E2E Distribution Doc ${tag}`)
    await expect(ccPage.locator('body')).toContainText('ግልባጭ (CC)')

    const ccTasks = await apiJson(ccPage, 'GET', '/workflows/tasks?scope=mine&status=open')
    const hasCcTask = (ccTasks.data.data || []).some(
      (t: any) => t.instance?.document_version?.document_id === docId
    )
    expect(hasCcTask).toBe(false)

    // Unauthorized forwarding by CC user without correspondence.forward from CC unit -> 403
    const unauthCcFwd = await apiJson(ccPage, 'POST', `/documents/${docId}/movements`, {
      from_unit_id: unitCcId,
      to_unit_id: unitForwardTargetId,
    })
    expect(unauthCcFwd.status).toBe(403)
    await ccCtx.close()

    // E. Unrelated user attempting to forward from issuing unit -> 403
    const unrelCtx = await browser.newContext()
    const unrelPage = await unrelCtx.newPage()
    await browserLogin(unrelPage, unrelatedUserEmail, password)
    const unauthFwd = await apiJson(unrelPage, 'POST', `/documents/${docId}/movements`, {
      from_unit_id: unitIssuingId,
      to_unit_id: unitForwardTargetId,
    })
    expect(unauthFwd.status).toBe(403)
    await unrelCtx.close()
  })
})
