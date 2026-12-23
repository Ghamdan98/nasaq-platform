import { useEffect, useMemo, useRef, useState } from 'react'
import { ChevronDown, Search } from 'lucide-react'
import {
  applyCommercialChartOfAccountsTemplate,
  accountingSetup,
  applyChartOfAccountsImport,
  createAccountingAccount,
  createAccountingFiscalYear,
  createAccountingPeriod,
  downloadChartOfAccountsTemplate,
  previewChartOfAccountsImport,
  updateAccountingAccount,
  updateAccountingFiscalYear,
  updateAccountingPeriod,
} from '../services/api'
import { saveDownload } from '../utils/employees'
import { PeriodCloseAction, PeriodCloseRequestsPanel } from '../components/accounting/PeriodClosePanel'
import { hasUserPermission } from '../utils/permissions'

const EMPTY_ACCOUNT = {
  code: '',
  name_ar: '',
  name_en: '',
  category: '',
  parent_account_id: '',
  is_group: false,
  is_active: true,
}

const EMPTY_YEAR = { name: '', starts_on: '', ends_on: '' }
const EMPTY_PERIOD = { fiscal_year_id: '', name: '', starts_on: '', ends_on: '' }
const EMPTY_ACCOUNT_LIST = []
const CATEGORY_LABELS = {
  asset: 'أصول',
  liability: 'التزامات',
  equity: 'حقوق ملكية',
  revenue: 'إيرادات',
  expense: 'مصروفات',
}

function buildAccountTree(accounts) {
  const nodes = new Map(accounts.map(account => [String(account.id), { ...account, children: [] }]))
  const roots = []

  for (const account of accounts) {
    const node = nodes.get(String(account.id))
    const parent = account.parent_account_id == null
      ? null
      : nodes.get(String(account.parent_account_id))
    if (parent && parent !== node) {
      parent.children.push(node)
    } else {
      roots.push(node)
    }
  }

  return roots
}

function flattenAccountTree(nodes) {
  return nodes.flatMap(node => [node, ...flattenAccountTree(node.children)])
}

function getAccountPath(account, accountsById) {
  const path = []
  const visited = new Set()
  let current = account

  while (current && !visited.has(String(current.id))) {
    visited.add(String(current.id))
    path.push(current)
    current = current.parent_account_id == null
      ? null
      : accountsById.get(String(current.parent_account_id))
  }

  return path.reverse()
}

function formatAccountPath(account, accountsById, includeCodes = false) {
  return getAccountPath(account, accountsById)
    .map(item => includeCodes ? `${item.code} — ${item.name_ar}` : item.name_ar)
    .join(' > ')
}

function matchesAccount(account, query) {
  if (!query) return false
  return [account.code, account.name_ar, account.name_en]
    .some(value => String(value || '').toLocaleLowerCase('ar').includes(query))
}

function filterAccountTree(nodes, query) {
  return nodes.reduce((visible, account) => {
    const children = filterAccountTree(account.children, query)
    if (!query || matchesAccount(account, query) || children.length > 0) {
      visible.push({ account, children })
    }
    return visible
  }, [])
}

function getDescendantIds(accountId, accounts) {
  const childrenByParent = new Map()
  for (const account of accounts) {
    const parentId = account.parent_account_id == null ? null : String(account.parent_account_id)
    if (parentId === null) continue
    const children = childrenByParent.get(parentId) || []
    children.push(String(account.id))
    childrenByParent.set(parentId, children)
  }

  const descendants = new Set()
  const pending = [String(accountId)]
  while (pending.length > 0) {
    const currentId = pending.pop()
    if (descendants.has(currentId)) continue
    descendants.add(currentId)
    pending.push(...(childrenByParent.get(currentId) || []))
  }
  return descendants
}

function accountErrorMessage(message) {
  const normalized = String(message || '').toLocaleLowerCase('en')
  if (normalized.includes('selected parent account id is invalid')) {
    return 'الحساب الأب المحدد غير متاح. اختر حسابًا تجميعيًا فعالًا من دليل هذه المنشأة.'
  }
  if (normalized.includes('code has already been taken')) {
    return 'رمز الحساب مستخدم بالفعل في هذه المنشأة.'
  }
  return message || 'تعذر حفظ الحساب. تحقق من البيانات وحاول مرة أخرى.'
}

function AccountTreeNode({
  node,
  expandedAccounts,
  onToggle,
  onEdit,
  canManage,
  busy,
  selectedAccountId,
  matchingAccountIds,
  selectedAccountRef,
  accountsById,
}) {
  const { account, children } = node
  const accountId = String(account.id)
  const expanded = expandedAccounts[accountId] ?? account.parent_account_id == null
  const selected = accountId === selectedAccountId
  const matched = matchingAccountIds.has(accountId)
  const canPost = account.is_active && !account.is_group && account.children.length === 0
  const childrenId = `account-children-${account.id}`

  return (
    <li className="min-w-0">
      <div
        ref={selected ? selectedAccountRef : undefined}
        aria-current={selected ? 'true' : undefined}
        className={`flex min-w-0 items-start gap-2 rounded-xl border p-3 transition ${
          selected
            ? 'border-blue-400 bg-blue-50 ring-2 ring-blue-200'
            : matched
              ? 'border-amber-300 bg-amber-50'
              : 'border-slate-200 bg-white'
        }`}
      >
        {children.length > 0 ? (
          <button
            type="button"
            className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
            aria-label={`${expanded ? 'طي' : 'فتح'} فرع ${account.code} ${account.name_ar}`}
            aria-expanded={expanded}
            aria-controls={childrenId}
            onClick={() => onToggle(account)}
          >
            <ChevronDown aria-hidden="true" className={`h-4 w-4 transition-transform ${expanded ? 'rotate-180' : ''}`} />
          </button>
        ) : (
          <span aria-hidden="true" className="mt-0.5 h-8 w-8 shrink-0" />
        )}

        <div className="min-w-0 flex-1">
          <div className="flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-1">
            <strong dir="ltr" className="shrink-0 text-sm text-slate-800">{account.code}</strong>
            <span aria-hidden="true" className="text-slate-400">—</span>
            <span className="min-w-0 break-words text-sm font-semibold text-slate-900">{account.name_ar}</span>
            {account.name_en && <span className="break-words text-xs text-slate-500" dir="auto">{account.name_en}</span>}
          </div>
          <div className="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
            <span className="rounded-full bg-slate-100 px-2 py-1 text-slate-600">{CATEGORY_LABELS[account.category] || account.category}</span>
            <span className={`rounded-full px-2 py-1 font-semibold ${account.is_group ? 'bg-indigo-50 text-indigo-700' : 'bg-cyan-50 text-cyan-800'}`}>
              {account.is_group ? 'تجميعي' : 'تفصيلي'}
            </span>
            <span className={`rounded-full px-2 py-1 ${account.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-200 text-slate-600'}`}>
              {account.is_active ? 'فعال' : 'غير نشط'}
            </span>
            <span className={`rounded-full px-2 py-1 ${canPost ? 'bg-blue-50 text-blue-700' : 'bg-slate-100 text-slate-500'}`}>
              {canPost ? 'قابل للترحيل' : 'غير قابل للترحيل'}
            </span>
            {account.children.length > 0 && <span className="text-slate-500">{account.children.length} حسابات فرعية</span>}
            <span className="sr-only">المسار: {formatAccountPath(account, accountsById)}</span>
          </div>
        </div>

        {canManage && (
          <button
            className="system-button shrink-0 px-3 py-1.5 text-sm"
            type="button"
            disabled={busy}
            onClick={() => onEdit(account)}
            aria-label={`تعديل الحساب ${account.code} ${account.name_ar}`}
          >
            تعديل
          </button>
        )}
      </div>

      {children.length > 0 && (
        <ul
          id={childrenId}
          hidden={!expanded}
          className="mr-3 mt-2 space-y-2 border-r-2 border-slate-200 pr-2 sm:mr-4 sm:pr-3"
        >
          {children.map(child => (
            <AccountTreeNode
              key={child.account.id}
              node={child}
              expandedAccounts={expandedAccounts}
              onToggle={onToggle}
              onEdit={onEdit}
              canManage={canManage}
              busy={busy}
              selectedAccountId={selectedAccountId}
              matchingAccountIds={matchingAccountIds}
              selectedAccountRef={selectedAccountRef}
              accountsById={accountsById}
            />
          ))}
        </ul>
      )}
    </li>
  )
}

export default function AccountingSetupPage({ user }) {
  const [data, setData] = useState(null)
  const [accountForm, setAccountForm] = useState(EMPTY_ACCOUNT)
  const [yearForm, setYearForm] = useState(EMPTY_YEAR)
  const [periodForm, setPeriodForm] = useState(EMPTY_PERIOD)
  const [editingAccount, setEditingAccount] = useState(null)
  const [editingYear, setEditingYear] = useState(null)
  const [editingPeriod, setEditingPeriod] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [accountSearch, setAccountSearch] = useState('')
  const [accountView, setAccountView] = useState('tree')
  const [expandedAccounts, setExpandedAccounts] = useState({})
  const [chartImportFile, setChartImportFile] = useState(null)
  const [chartImportPreview, setChartImportPreview] = useState(null)
  const [chartImportIssues, setChartImportIssues] = useState([])
  const [chartImportBusy, setChartImportBusy] = useState(false)
  const [chartImportReplaceExisting, setChartImportReplaceExisting] = useState(false)
  const chartImportFileRef = useRef(null)
  const [selectedAccountId, setSelectedAccountId] = useState('')
  const selectedAccountRef = useRef(null)
  const canManage = hasUserPermission(user, 'manage_accounting_setup')
  const [closeRefreshKey, setCloseRefreshKey] = useState(0)
  const [closeAccess, setCloseAccess] = useState({ canRequest: false, pendingPeriodIds: [] })
  const onClosePermissions = (permissions, pendingRequests) => setCloseAccess({
    canRequest: Boolean(permissions?.can_request),
    pendingPeriodIds: pendingRequests.map(closeRequest => closeRequest.period?.id),
  })
  const onPeriodCloseChanged = async text => {
    setError('')
    await refresh()
    setCloseRefreshKey(key => key + 1)
    setMessage(text)
  }
  const onPeriodCloseError = text => {
    setMessage('')
    setError(text)
  }
  const accounts = data?.accounts || EMPTY_ACCOUNT_LIST
  const accountsById = useMemo(() => new Map(accounts.map(account => [String(account.id), account])), [accounts])
  const accountTree = useMemo(() => buildAccountTree(accounts), [accounts])
  const flatAccountTree = useMemo(() => flattenAccountTree(accountTree), [accountTree])
  const normalizedAccountSearch = accountSearch.trim().toLocaleLowerCase('ar')
  const matchingAccountIds = useMemo(() => new Set(
    accounts.filter(account => matchesAccount(account, normalizedAccountSearch)).map(account => String(account.id)),
  ), [accounts, normalizedAccountSearch])
  const filteredAccountTree = useMemo(
    () => filterAccountTree(accountTree, normalizedAccountSearch),
    [accountTree, normalizedAccountSearch],
  )
  const filteredAccounts = useMemo(
    () => normalizedAccountSearch
      ? accounts.filter(account => matchesAccount(account, normalizedAccountSearch))
      : accounts,
    [accounts, normalizedAccountSearch],
  )
  const branchAccountIds = useMemo(
    () => flatAccountTree.filter(account => account.children.length > 0).map(account => String(account.id)),
    [flatAccountTree],
  )
  const accountIdsWithChildren = useMemo(
    () => new Set(flatAccountTree.filter(account => account.children.length > 0).map(account => String(account.id))),
    [flatAccountTree],
  )
  const excludedParentIds = useMemo(
    () => editingAccount ? getDescendantIds(editingAccount.id, accounts) : new Set(),
    [editingAccount, accounts],
  )
  const eligibleParentAccounts = useMemo(
    () => accounts.filter(account => account.is_group && account.is_active && !excludedParentIds.has(String(account.id))),
    [accounts, excludedParentIds],
  )
  const selectedParent = accountForm.parent_account_id
    ? accountsById.get(String(accountForm.parent_account_id))
    : null
  const draftAccountLabel = [accountForm.code.trim(), accountForm.name_ar.trim()].filter(Boolean).join(' — ') || 'حساب جديد'
  const proposedAccountPath = selectedParent
    ? `${formatAccountPath(selectedParent, accountsById)} > ${draftAccountLabel}`
    : `الجذر > ${draftAccountLabel}`

  useEffect(() => {
    selectedAccountRef.current?.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
  }, [selectedAccountId, data])

  const refresh = async () => {
    const result = await accountingSetup()
    setData(result)
    return result
  }

  const downloadChartTemplate = async () => {
    setChartImportBusy(true)
    setError('')
    setMessage('')
    try {
      saveDownload(await downloadChartOfAccountsTemplate())
      setMessage('تم تنزيل دليل حسابات تجاري عام بصيغة Excel. راجعه وعدّله حسب نشاط منشأتك قبل رفعه.')
    } catch (requestError) {
      setError(requestError.message)
    } finally {
      setChartImportBusy(false)
    }
  }

  const previewChartImport = async event => {
    event.preventDefault()
    if (!chartImportFile) {
      setChartImportIssues([{ row: 1, column: 'file', reason: 'اختر ملف Excel بصيغة XLSX أولًا.' }])
      return
    }

    setChartImportBusy(true)
    setError('')
    setMessage('')
    setChartImportIssues([])
    setChartImportPreview(null)
    try {
      setChartImportPreview(await previewChartOfAccountsImport(chartImportFile, chartImportReplaceExisting))
    } catch (requestError) {
      setChartImportIssues(requestError.details || [])
      setError(requestError.details?.length ? 'تعذر إعداد المعاينة. راجع أخطاء الملف أدناه.' : requestError.message)
    } finally {
      setChartImportBusy(false)
    }
  }

  const applyChartImport = async () => {
    if (!chartImportPreview || chartImportBusy) return
    const confirmed = chartImportPreview.replace_existing
      ? window.confirm(
          `سيتم استبدال الدليل الحالي: حذف ${chartImportPreview.existing_accounts_to_remove} حسابًا ثم إنشاء ${chartImportPreview.total_accounts} حسابًا من الملف. سيُحفظ الدليل القديم في نسخة خاصة. يتعذر الاستبدال إذا وُجدت قيود محاسبية. هل تؤكد؟`,
        )
      : window.confirm(
          `سيتم إضافة ${chartImportPreview.total_accounts} حسابًا جديدًا إلى دليل المنشأة. لن يتم استبدال الحسابات الموجودة أو تعديلها. هل تؤكد التطبيق؟`,
        )
    if (!confirmed) return

    setChartImportBusy(true)
    setError('')
    setMessage('')
    try {
      const result = await applyChartOfAccountsImport(chartImportPreview.preview_token)
      await refresh()
      setChartImportPreview(null)
      setChartImportFile(null)
      setChartImportReplaceExisting(false)
      if (chartImportFileRef.current) chartImportFileRef.current.value = ''
      setChartImportIssues([])
      setMessage(result.replace_existing
        ? `تم استبدال الدليل وإضافة ${result.accounts_created} حسابًا. النسخة السابقة: ${result.backup_archive || 'لم تكن هناك حسابات سابقة'}.`
        : `تمت إضافة ${result.accounts_created} حسابًا إلى دليل الحسابات.`)
    } catch (requestError) {
      setChartImportIssues(requestError.details || [])
      setError(requestError.details?.length ? 'تعذر تطبيق المعاينة. راجع الأخطاء أدناه.' : requestError.message)
    } finally {
      setChartImportBusy(false)
    }
  }

  useEffect(() => {
    let active = true
    accountingSetup()
      .then(result => {
        if (active) setData(result)
      })
      .catch(requestError => {
        if (active) setError(requestError.message)
      })

    return () => { active = false }
  }, [])

  const run = async (action, getErrorMessage = requestError => requestError.message) => {
    setBusy(true)
    setError('')
    setMessage('')
    try {
      await action()
    } catch (requestError) {
      setError(getErrorMessage(requestError))
    } finally {
      setBusy(false)
    }
  }

  const saveAccount = event => {
    event.preventDefault()
    run(async () => {
      const body = {
        ...accountForm,
        parent_account_id: accountForm.parent_account_id || null,
      }
      const saved = editingAccount
        ? await updateAccountingAccount(editingAccount.id, body)
        : await createAccountingAccount(body)
      const refreshed = await refresh()
      if (!editingAccount && !saved?.account) {
        throw new Error('لم يُرجع الخادم بيانات الحساب المحفوظ.')
      }
      if (!editingAccount) {
        const refreshedAccountsById = new Map(refreshed.accounts.map(account => [String(account.id), account]))
        const newAccount = refreshedAccountsById.get(String(saved.account.id))
        const ancestors = newAccount ? getAccountPath(newAccount, refreshedAccountsById).slice(0, -1) : []
        setExpandedAccounts(previous => ({
          ...previous,
          ...Object.fromEntries(ancestors.map(account => [String(account.id), true])),
        }))
        setAccountSearch('')
        setAccountView('tree')
        setSelectedAccountId(String(saved.account.id))
      } else {
        setSelectedAccountId(String(editingAccount.id))
      }
      setAccountForm(EMPTY_ACCOUNT)
      setEditingAccount(null)
      setMessage('تم حفظ الحساب.')
    }, requestError => accountErrorMessage(requestError.message))
  }

  const applyChartTemplate = () => {
    if (!window.confirm('سيُنشأ دليل الحسابات التجاري المقترح لهذه المنشأة فقط. لا يمكن تطبيقه إذا كان لديها أي حسابات موجودة. هل تريد المتابعة؟')) return
    run(async () => {
      const result = await applyCommercialChartOfAccountsTemplate()
      await refresh()
      setMessage(`تم إنشاء ${result.accounts_created} حسابًا من القالب التجاري المقترح.`)
    })
  }

  const editAccount = account => {
    setSelectedAccountId(String(account.id))
    setEditingAccount(account)
    setAccountForm({
      code: account.code,
      name_ar: account.name_ar,
      name_en: account.name_en || '',
      category: account.category,
      parent_account_id: account.parent_account_id || '',
      is_group: account.is_group,
      is_active: account.is_active,
    })
  }

  const toggleAccount = account => {
    const id = String(account.id)
    const expanded = expandedAccounts[id] ?? account.parent_account_id == null
    setExpandedAccounts(previous => ({ ...previous, [id]: !expanded }))
  }

  const setAllAccountsExpanded = expanded => {
    setExpandedAccounts(Object.fromEntries(branchAccountIds.map(id => [id, expanded])))
  }

  const searchAccounts = value => {
    setAccountSearch(value)
    const query = value.trim().toLocaleLowerCase('ar')
    if (!query) return

    const ancestors = new Set()
    for (const account of accounts.filter(item => matchesAccount(item, query))) {
      for (const item of getAccountPath(account, accountsById).slice(0, -1)) {
        ancestors.add(String(item.id))
      }
    }
    if (ancestors.size > 0) {
      setExpandedAccounts(previous => ({
        ...previous,
        ...Object.fromEntries([...ancestors].map(id => [id, true])),
      }))
    }
  }

  const saveYear = event => {
    event.preventDefault()
    run(async () => {
      if (editingYear) {
        await updateAccountingFiscalYear(editingYear.id, yearForm)
      } else {
        await createAccountingFiscalYear(yearForm)
      }
      setYearForm(EMPTY_YEAR)
      setEditingYear(null)
      await refresh()
      setMessage('تم حفظ السنة المالية.')
    })
  }

  const editYear = year => {
    setEditingYear(year)
    setYearForm({
      name: year.name,
      starts_on: year.starts_on,
      ends_on: year.ends_on,
    })
  }

  const savePeriod = event => {
    event.preventDefault()
    run(async () => {
      const { fiscal_year_id: fiscalYearId, ...body } = periodForm
      if (editingPeriod) {
        await updateAccountingPeriod(editingPeriod.id, body)
      } else {
        await createAccountingPeriod(fiscalYearId, body)
      }
      setPeriodForm(previous => ({ ...EMPTY_PERIOD, fiscal_year_id: previous.fiscal_year_id }))
      setEditingPeriod(null)
      await refresh()
      setMessage('تم حفظ الفترة.')
    })
  }

  const editPeriod = (period, fiscalYearId) => {
    setEditingPeriod(period)
    setPeriodForm({
      fiscal_year_id: String(fiscalYearId),
      name: period.name,
      starts_on: period.starts_on,
      ends_on: period.ends_on,
    })
  }

  const cancelAccountEdit = () => {
    setEditingAccount(null)
    setAccountForm(EMPTY_ACCOUNT)
  }

  const cancelYearEdit = () => {
    setEditingYear(null)
    setYearForm(EMPTY_YEAR)
  }

  const cancelPeriodEdit = () => {
    setEditingPeriod(null)
    setPeriodForm(previous => ({ ...EMPTY_PERIOD, fiscal_year_id: previous.fiscal_year_id }))
  }

  return (
    <main className="system-stack">
      <header className="system-panel system-stack">
        <h1 className="text-2xl font-bold">دليل الحسابات والفترات</h1>
        <p>إعداد خاص بالمنشأة. لا تُنشأ الحسابات تلقائيًا، ولا تنشئ هذه الشاشة قيودًا أو تسمح بترحيلها.</p>
        <p className="system-alert">قالب الحسابات اختياري ونقطة بداية قابلة للتعديل؛ لا يمثل دليلًا مفروضًا من IFRS أو اعتمادًا محاسبيًا.</p>
      </header>

      {error && <p className="system-alert system-error" role="alert">{error}</p>}
      {message && <p className="system-alert" role="status">{message}</p>}
      {/* Pending close/reopen requests sit at the top so approvers see them first. */}
      <PeriodCloseRequestsPanel
        currentUserId={user?.id}
        refreshKey={closeRefreshKey}
        onChanged={onPeriodCloseChanged}
        onError={onPeriodCloseError}
        onPermissions={onClosePermissions}
      />
      {!data && !error && <p className="system-panel" role="status">جارٍ تحميل الإعداد…</p>}
      {data && (
        <>
          <section className="system-panel system-stack">
            <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
              <div>
                <h2 className="text-lg font-bold">دليل الحسابات</h2>
                <p className="text-sm text-slate-500">{data.accounts.length} حسابًا · الترتيب حسب الرمز</p>
              </div>
              {data.accounts.length > 0 && (
                <div className="flex flex-wrap gap-2" role="group" aria-label="طريقة عرض دليل الحسابات">
                  <button
                    className={`system-button ${accountView === 'tree' ? 'system-button-primary' : ''}`}
                    type="button"
                    aria-pressed={accountView === 'tree'}
                    onClick={() => setAccountView('tree')}
                  >
                    عرض الشجرة
                  </button>
                  <button
                    className={`system-button ${accountView === 'table' ? 'system-button-primary' : ''}`}
                    type="button"
                    aria-pressed={accountView === 'table'}
                    onClick={() => setAccountView('table')}
                  >
                    عرض الجدول
                  </button>
                </div>
              )}
            </div>
            {canManage && data.accounts.length === 0 && (
              <div className="system-preview system-stack">
                <p>يمكنك إنشاء شجرة حسابات تجارية مقترحة لهذه المنشأة. الحسابات التي تعتمد على انطباق سياسة أو التزام معين ستبدأ متوقفة.</p>
                <button className="system-button system-button-primary" type="button" disabled={busy} onClick={applyChartTemplate}>
                  تطبيق قالب دليل الحسابات التجاري
                </button>
              </div>
            )}
            {canManage && (
              <section className="system-preview system-stack" aria-labelledby="chart-import-title">
                <div>
                  <h3 id="chart-import-title" className="font-bold">استيراد شجرة الحسابات من Excel</h3>
                  <p className="text-sm text-slate-600">
                    يمكنك إضافة حسابات جديدة أو اختيار استبدال الدليل بالكامل بعد المعاينة. يتطلب الاستبدال تأكيدًا صريحًا ولا يُسمح به عند وجود قيود محاسبية.
                  </p>
                </div>
                <div className="flex flex-wrap gap-2">
                  <button className="system-button" type="button" disabled={chartImportBusy} onClick={downloadChartTemplate}>
                    {chartImportBusy ? 'جارٍ المعالجة…' : 'تنزيل نموذج Excel'}
                  </button>
                </div>
                <form className="system-stack" onSubmit={previewChartImport}>
                  <label className="system-label">
                    <span>ملف شجرة الحسابات بصيغة XLSX (حتى 2000 حساب)</span>
                    <input
                      ref={chartImportFileRef}
                      className="system-input"
                      type="file"
                      accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                      disabled={chartImportBusy}
                      onChange={event => {
                        setChartImportFile(event.target.files?.[0] || null)
                        setChartImportPreview(null)
                        setChartImportIssues([])
                        setError('')
                      }}
                    />
                  </label>
                  {accounts.length > 0 && (
                    <label className="flex items-start gap-2 text-sm text-slate-700">
                      <input
                        type="checkbox"
                        checked={chartImportReplaceExisting}
                        disabled={chartImportBusy}
                        onChange={event => {
                          setChartImportReplaceExisting(event.target.checked)
                          setChartImportPreview(null)
                          setChartImportIssues([])
                          setError('')
                        }}
                      />
                      <span>
                        استبدال الدليل الحالي بالكامل
                        <span className="mt-1 block text-xs text-amber-800">
                          يحذف الحسابات الحالية ويستبدلها بمحتوى الملف بعد التأكيد. يُحفظ الدليل السابق في نسخة خاصة، ويُمنع الاستبدال عند وجود أي قيد محاسبي.
                        </span>
                      </span>
                    </label>
                  )}
                  <p className="text-xs text-slate-500">
                    يجب أن يحتوي الصف الأول على الأعمدة: code, name_ar, name_en, category, parent_code, is_group, is_active.
                    اترك parent_code فارغًا للحساب الجذري؛ وتكون قيم التصنيف باللغة الإنجليزية كما في ورقة التعليمات.
                  </p>
                  <div className="system-actions">
                    <button className="system-button system-button-primary" type="submit" disabled={chartImportBusy || !chartImportFile}>
                      {chartImportBusy ? 'جارٍ فحص الملف…' : 'معاينة الاستيراد'}
                    </button>
                  </div>
                </form>

                {chartImportIssues.length > 0 && (
                  <div className="system-alert system-error" role="alert">
                    <p className="font-bold">أخطاء تمنع الاستيراد:</p>
                    <ul className="mt-2 list-inside list-disc space-y-1">
                      {chartImportIssues.map((issue, index) => (
                        <li key={`${issue.row}-${issue.column}-${index}`}>
                          الصف {issue.row}، العمود {issue.column}: {issue.reason}
                        </li>
                      ))}
                    </ul>
                  </div>
                )}

                {chartImportPreview && (
                  <div className="system-stack" aria-live="polite">
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">
                      معاينة صالحة: {chartImportPreview.replace_existing
                        ? `استبدال ${chartImportPreview.existing_accounts_to_remove} حسابًا بـ ${chartImportPreview.total_accounts} حسابًا من الملف`
                        : `${chartImportPreview.total_accounts} حسابًا جديدًا`}
                      {' · '}جذري: {chartImportPreview.root_accounts}
                      {' · '}تجميعي: {chartImportPreview.group_accounts}
                      {' · '}تفصيلي: {chartImportPreview.detail_accounts}
                      <p className="mt-1 font-semibold">
                        {chartImportPreview.replace_existing
                          ? 'سيُحفظ الدليل الحالي في نسخة خاصة قبل الاستبدال. سيتم إلغاء المعاينة تلقائيًا بعد 15 دقيقة.'
                          : 'لن تتغير الحسابات الحالية. سيتم إلغاء المعاينة تلقائيًا بعد 15 دقيقة.'}
                      </p>
                    </div>
                    <div className="max-h-80 overflow-auto rounded-xl border border-slate-200">
                      <table className="w-full min-w-[760px] text-right text-sm">
                        <thead className="sticky top-0 bg-slate-100">
                          <tr>
                            {['صف Excel', 'الرمز', 'اسم الحساب', 'التصنيف', 'رمز الأب', 'النوع', 'الحالة'].map(label => (
                              <th className="p-2" key={label}>{label}</th>
                            ))}
                          </tr>
                        </thead>
                        <tbody>
                          {chartImportPreview.accounts.map(account => (
                            <tr className="border-t border-slate-200" key={`${account.row}-${account.code}`}>
                              <td className="p-2">{account.row}</td>
                              <td className="p-2" dir="ltr">{account.code}</td>
                              <td className="p-2">{account.name_ar}</td>
                              <td className="p-2">{CATEGORY_LABELS[account.category] || account.category}</td>
                              <td className="p-2" dir="ltr">{account.parent_code || '—'}</td>
                              <td className="p-2">{account.is_group ? 'تجميعي' : 'تفصيلي'}</td>
                              <td className="p-2">{account.is_active ? 'فعال' : 'غير فعال'}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                    <div className="system-actions">
                      <button className="system-button system-button-primary" type="button" disabled={chartImportBusy} onClick={applyChartImport}>
                        {chartImportBusy
                          ? (chartImportPreview.replace_existing ? 'جارٍ استبدال الدليل…' : 'جارٍ إضافة الحسابات…')
                          : (chartImportPreview.replace_existing ? 'تأكيد استبدال الدليل' : 'تأكيد إضافة الحسابات')}
                      </button>
                      <button
                        className="system-button"
                        type="button"
                        disabled={chartImportBusy}
                        onClick={() => { setChartImportPreview(null); setChartImportIssues([]) }}
                      >
                        إلغاء المعاينة
                      </button>
                    </div>
                  </div>
                )}
              </section>
            )}
            {canManage && (
              <form className="system-stack" onSubmit={saveAccount}>
                <h3 className="font-bold">{editingAccount ? 'تعديل حساب' : 'إضافة حساب'}</h3>
                <div className="system-grid">
                  <label className="system-label">رمز الحساب
                    <input className="system-input" required maxLength={64} value={accountForm.code} disabled={busy} onChange={event => setAccountForm(previous => ({ ...previous, code: event.target.value }))} />
                  </label>
                  <label className="system-label">اسم الحساب بالعربية
                    <input className="system-input" required maxLength={255} value={accountForm.name_ar} disabled={busy} onChange={event => setAccountForm(previous => ({ ...previous, name_ar: event.target.value }))} />
                  </label>
                  <label className="system-label">اسم الحساب بلغة إضافية (اختياري)
                    <input className="system-input" maxLength={255} value={accountForm.name_en} disabled={busy} onChange={event => setAccountForm(previous => ({ ...previous, name_en: event.target.value }))} />
                  </label>
                  <label className="system-label">التصنيف
                    <select className="system-input" required value={accountForm.category} disabled={busy} onChange={event => setAccountForm(previous => ({ ...previous, category: event.target.value }))}>
                      <option value="">اختر تصنيفًا</option>
                      {data.categories.map(category => <option value={category} key={category}>{CATEGORY_LABELS[category] || category}</option>)}
                    </select>
                  </label>
                  <div className="system-label min-w-0">
                    <label htmlFor="account-parent">الحساب الأب (اختياري للحساب الجذري)</label>
                    <select
                      id="account-parent"
                      className="system-input min-w-0"
                      value={accountForm.parent_account_id}
                      disabled={busy}
                      onChange={event => setAccountForm(previous => ({ ...previous, parent_account_id: event.target.value }))}
                    >
                      <option value="">حساب جذري — دون حساب أب</option>
                      {editingAccount && selectedParent && !eligibleParentAccounts.some(account => String(account.id) === String(selectedParent.id)) && (
                        <option value={selectedParent.id} disabled>
                          {selectedParent.code} — {selectedParent.name_ar} (أب حالي غير متاح)
                        </option>
                      )}
                      {eligibleParentAccounts.map(account => (
                        <option value={account.id} key={account.id}>
                          {formatAccountPath(account, accountsById, true)}
                        </option>
                      ))}
                    </select>
                    {selectedParent && (
                      <small className="break-words text-slate-500" dir="auto">
                        مسار الحساب الأب: {formatAccountPath(selectedParent, accountsById)}
                      </small>
                    )}
                    <p className="break-words text-xs font-medium text-blue-700" aria-live="polite" dir="auto">
                      المسار المتوقع: {proposedAccountPath}
                    </p>
                  </div>
                </div>
                <label className="system-label flex items-center gap-2">
                  <input type="checkbox" checked={accountForm.is_group} disabled={busy} onChange={event => setAccountForm(previous => ({ ...previous, is_group: event.target.checked }))} />
                  حساب تجميعي (غير مخصص للترحيل)
                </label>
                {editingAccount && (
                  <label className="system-label flex items-center gap-2">
                    <input type="checkbox" checked={accountForm.is_active} disabled={busy} onChange={event => setAccountForm(previous => ({ ...previous, is_active: event.target.checked }))} />
                    الحساب فعال
                  </label>
                )}
                <div className="system-actions">
                  <button className="system-button system-button-primary" type="submit" disabled={busy}>{editingAccount ? 'حفظ التعديل' : 'إضافة الحساب'}</button>
                  {editingAccount && <button className="system-button" type="button" disabled={busy} onClick={cancelAccountEdit}>إلغاء التعديل</button>}
                </div>
              </form>
            )}
            {data.accounts.length === 0 ? <p>لا توجد حسابات معرفة لهذه المنشأة.</p> : (
              <>
                <label className="system-label">
                  <span>البحث بالرمز أو الاسم</span>
                  <span className="relative block">
                    <Search aria-hidden="true" className="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                    <input
                      className="system-input pr-10"
                      type="search"
                      value={accountSearch}
                      onChange={event => searchAccounts(event.target.value)}
                      placeholder="أدخل رمز الحساب أو اسمه"
                      aria-label="البحث في دليل الحسابات بالرمز أو الاسم"
                    />
                  </span>
                </label>
                {normalizedAccountSearch && (
                  <p className="text-sm text-slate-600" role="status">
                    {matchingAccountIds.size > 0 ? `عدد النتائج: ${matchingAccountIds.size}` : 'لا توجد حسابات مطابقة للبحث.'}
                  </p>
                )}

                {accountView === 'tree' ? (
                  <div className="system-stack">
                    <div className="flex flex-wrap gap-2">
                      <button
                        className="system-button"
                        type="button"
                        disabled={branchAccountIds.length === 0}
                        onClick={() => setAllAccountsExpanded(true)}
                      >
                        فتح جميع الفروع
                      </button>
                      <button
                        className="system-button"
                        type="button"
                        disabled={branchAccountIds.length === 0}
                        onClick={() => setAllAccountsExpanded(false)}
                      >
                        طيّ جميع الفروع
                      </button>
                    </div>
                    {filteredAccountTree.length === 0 ? (
                      <p className="rounded-xl bg-slate-50 p-4 text-sm text-slate-600">لا توجد حسابات مطابقة للبحث.</p>
                    ) : (
                      <ul className="space-y-2" aria-label="شجرة الحسابات">
                        {filteredAccountTree.map(node => (
                          <AccountTreeNode
                            key={node.account.id}
                            node={node}
                            expandedAccounts={expandedAccounts}
                            onToggle={toggleAccount}
                            onEdit={editAccount}
                            canManage={canManage}
                            busy={busy}
                            selectedAccountId={selectedAccountId}
                            matchingAccountIds={matchingAccountIds}
                            selectedAccountRef={selectedAccountRef}
                            accountsById={accountsById}
                          />
                        ))}
                      </ul>
                    )}
                  </div>
                ) : filteredAccounts.length === 0 ? (
                  <p className="rounded-xl bg-slate-50 p-4 text-sm text-slate-600">لا توجد حسابات مطابقة للبحث.</p>
                ) : (
                  <div className="overflow-hidden rounded-xl border border-slate-200">
                    <table className="w-full table-fixed text-right">
                      <thead className="bg-slate-50 text-xs text-slate-600">
                        <tr>
                          <th className="w-20 p-2 sm:w-28 sm:p-3">الرمز</th>
                          <th className="p-2 sm:p-3">الحساب</th>
                          <th className="w-20 p-2 sm:w-32 sm:p-3">النوع</th>
                          <th className="hidden p-3 sm:table-cell">الحالة</th>
                          <th className="hidden p-3 lg:table-cell">المسار</th>
                          {canManage && <th className="w-16 p-2 sm:w-24 sm:p-3">إجراء</th>}
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-200 text-sm">
                        {filteredAccounts.map(account => {
                          const accountId = String(account.id)
                          const canPost = account.is_active && !account.is_group && !accountIdsWithChildren.has(accountId)
                          const parentPath = getAccountPath(account, accountsById).slice(0, -1).map(item => item.name_ar).join(' > ')
                          return (
                            <tr
                              key={account.id}
                              aria-current={accountId === selectedAccountId ? 'true' : undefined}
                              className={accountId === selectedAccountId ? 'bg-blue-50' : matchingAccountIds.has(accountId) ? 'bg-amber-50' : ''}
                            >
                              <td className="break-all p-2 sm:p-3" dir="ltr">{account.code}</td>
                              <td className="break-words p-2 sm:p-3">
                                <span className="font-semibold">{account.name_ar}</span>
                                <span className="mt-1 block text-xs text-slate-500 sm:hidden">
                                  {account.is_active ? 'فعال' : 'غير نشط'} · {canPost ? 'قابل للترحيل' : 'غير قابل للترحيل'}
                                </span>
                              </td>
                              <td className="break-words p-2 text-xs sm:p-3 sm:text-sm">
                                {account.is_group ? 'تجميعي' : 'تفصيلي'}
                                <span className="mt-1 hidden text-xs text-slate-500 sm:block">
                                  {CATEGORY_LABELS[account.category] || account.category}
                                </span>
                              </td>
                              <td className="hidden p-3 sm:table-cell">{account.is_active ? 'فعال' : 'غير نشط'} · {canPost ? 'قابل للترحيل' : 'غير قابل للترحيل'}</td>
                              <td className="break-words p-3 text-xs text-slate-600 hidden lg:table-cell" dir="auto">
                                {parentPath || 'جذر'}
                              </td>
                              {canManage && (
                                <td className="p-2 sm:p-3">
                                  <button
                                    className="system-button px-2 py-1 text-xs sm:px-3 sm:text-sm"
                                    type="button"
                                    disabled={busy}
                                    onClick={() => editAccount(account)}
                                    aria-label={`تعديل الحساب ${account.code} ${account.name_ar}`}
                                  >
                                    تعديل
                                  </button>
                                </td>
                              )}
                            </tr>
                          )
                        })}
                      </tbody>
                    </table>
                  </div>
                )}
              </>
            )}
          </section>

          <section className="system-panel system-stack">
            <h2 className="text-lg font-bold">السنوات المالية والفترات</h2>
            {canManage && (
              <form className="system-stack" onSubmit={saveYear}>
                <h3 className="font-bold">{editingYear ? 'تعديل سنة مالية' : 'إضافة سنة مالية'}</h3>
                <div className="system-grid">
                  <label className="system-label">اسم السنة
                    <input className="system-input" required maxLength={100} value={yearForm.name} disabled={busy} onChange={event => setYearForm(previous => ({ ...previous, name: event.target.value }))} />
                  </label>
                  <label className="system-label">تاريخ البداية
                    <input className="system-input" type="date" required value={yearForm.starts_on} disabled={busy} onChange={event => setYearForm(previous => ({ ...previous, starts_on: event.target.value }))} />
                  </label>
                  <label className="system-label">تاريخ النهاية
                    <input className="system-input" type="date" required value={yearForm.ends_on} disabled={busy} onChange={event => setYearForm(previous => ({ ...previous, ends_on: event.target.value }))} />
                  </label>
                </div>
                <div className="system-actions">
                  <button className="system-button system-button-primary" type="submit" disabled={busy}>{editingYear ? 'حفظ التعديل' : 'إضافة السنة'}</button>
                  {editingYear && <button className="system-button" type="button" disabled={busy} onClick={cancelYearEdit}>إلغاء التعديل</button>}
                </div>
              </form>
            )}

            {data.fiscal_years.length === 0 ? <p>لا توجد سنوات مالية معرفة لهذه المنشأة.</p> : data.fiscal_years.map(year => (
              <section className="system-preview system-stack" key={year.id}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                  <div>
                    <h3 className="font-bold">{year.name}</h3>
                    <p dir="ltr">{year.starts_on} — {year.ends_on}</p>
                  </div>
                  {canManage && <button className="system-button" type="button" disabled={busy} onClick={() => editYear(year)}>تعديل السنة</button>}
                </div>
                <h4 className="font-bold">الفترات المعرفة</h4>
                {year.periods.length === 0 ? <p>لا توجد فترات معرفة لهذه السنة.</p> : year.periods.map(period => (
                  <div className="flex flex-wrap items-center justify-between gap-3" key={period.id}>
                    <p>{period.name} <span dir="ltr">({period.starts_on} — {period.ends_on})</span></p>
                    <div className="system-actions">
                      <PeriodCloseAction
                        period={period}
                        canRequest={closeAccess.canRequest}
                        hasPendingRequest={closeAccess.pendingPeriodIds.includes(period.id)}
                        busy={busy}
                        onDone={onPeriodCloseChanged}
                        onError={onPeriodCloseError}
                      />
                      {canManage && (period.status || (period.is_open ? 'open' : 'closed')) === 'open' && <button className="system-button" type="button" disabled={busy} onClick={() => editPeriod(period, year.id)}>تعديل الفترة</button>}
                    </div>
                  </div>
                ))}
              </section>
            ))}

            {canManage && (
              <form className="system-stack border-t border-slate-200 pt-4" onSubmit={savePeriod}>
                <h3 className="font-bold">{editingPeriod ? 'تعديل فترة' : 'إضافة فترة'}</h3>
                <div className="system-grid">
                  <label className="system-label">السنة المالية
                    <select className="system-input" required value={periodForm.fiscal_year_id} disabled={busy || Boolean(editingPeriod)} onChange={event => setPeriodForm(previous => ({ ...previous, fiscal_year_id: event.target.value }))}>
                      <option value="">اختر السنة</option>
                      {data.fiscal_years.map(year => <option value={year.id} key={year.id}>{year.name}</option>)}
                    </select>
                  </label>
                  <label className="system-label">اسم الفترة
                    <input className="system-input" required maxLength={100} value={periodForm.name} disabled={busy} onChange={event => setPeriodForm(previous => ({ ...previous, name: event.target.value }))} />
                  </label>
                  <label className="system-label">تاريخ البداية
                    <input className="system-input" type="date" required value={periodForm.starts_on} disabled={busy} onChange={event => setPeriodForm(previous => ({ ...previous, starts_on: event.target.value }))} />
                  </label>
                  <label className="system-label">تاريخ النهاية
                    <input className="system-input" type="date" required value={periodForm.ends_on} disabled={busy} onChange={event => setPeriodForm(previous => ({ ...previous, ends_on: event.target.value }))} />
                  </label>
                </div>
                <div className="system-actions">
                  <button className="system-button system-button-primary" type="submit" disabled={busy || data.fiscal_years.length === 0}>{editingPeriod ? 'حفظ التعديل' : 'إضافة الفترة'}</button>
                  {editingPeriod && <button className="system-button" type="button" disabled={busy} onClick={cancelPeriodEdit}>إلغاء التعديل</button>}
                </div>
              </form>
            )}
          </section>
        </>
      )}
    </main>
  )
}
