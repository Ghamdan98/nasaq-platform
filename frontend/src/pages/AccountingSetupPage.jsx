import { useEffect, useState } from 'react'
import {
  accountingSetup,
  createAccountingAccount,
  createAccountingFiscalYear,
  createAccountingPeriod,
  updateAccountingAccount,
  updateAccountingFiscalYear,
  updateAccountingPeriod,
} from '../services/api'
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
const CATEGORY_LABELS = {
  asset: 'أصول',
  liability: 'التزامات',
  equity: 'حقوق ملكية',
  revenue: 'إيرادات',
  expense: 'مصروفات',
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
  const canManage = hasUserPermission(user, 'manage_accounting_setup')

  const refresh = async () => {
    const result = await accountingSetup()
    setData(result)
    return result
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

  const run = async action => {
    setBusy(true)
    setError('')
    setMessage('')
    try {
      await action()
    } catch (requestError) {
      setError(requestError.message)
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
      if (editingAccount) {
        await updateAccountingAccount(editingAccount.id, body)
      } else {
        await createAccountingAccount(body)
      }
      setAccountForm(EMPTY_ACCOUNT)
      setEditingAccount(null)
      await refresh()
      setMessage('تم حفظ الحساب.')
    })
  }

  const editAccount = account => {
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

  const togglePeriod = period => {
    const opening = !period.is_open
    const action = opening ? 'إعادة فتح' : 'إقفال'
    if (!window.confirm(`هل تريد ${action} الفترة «${period.name}»؟`)) return
    run(async () => {
      await updateAccountingPeriod(period.id, { is_open: opening })
      await refresh()
      setMessage(opening ? 'تمت إعادة فتح الفترة.' : 'تم إقفال الفترة.')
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
        <p>إعداد يدوي خاص بالمنشأة. لا تُنشأ حسابات أو فترات افتراضية، ولا تنشئ هذه الشاشة قيودًا أو تسمح بترحيلها.</p>
        <p className="system-alert">أدخل التصنيفات والتواريخ وفق سياسة اعتمدتها المنشأة ومراجعها المختص. لا يوجد قالب محاسبي أو تقويم مفروض.</p>
      </header>

      {error && <p className="system-alert system-error" role="alert">{error}</p>}
      {message && <p className="system-alert" role="status">{message}</p>}
      {!data && !error && <p className="system-panel" role="status">جارٍ تحميل الإعداد…</p>}
      {data && (
        <>
          <section className="system-panel system-stack">
            <h2 className="text-lg font-bold">دليل الحسابات</h2>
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
                  <label className="system-label">الحساب الأب (اختياري)
                    <select className="system-input" value={accountForm.parent_account_id} disabled={busy} onChange={event => setAccountForm(previous => ({ ...previous, parent_account_id: event.target.value }))}>
                      <option value="">بدون حساب أب</option>
                      {data.accounts.filter(account => account.is_group && account.is_active && account.id !== editingAccount?.id).map(account => (
                        <option value={account.id} key={account.id}>{account.code} — {account.name_ar}</option>
                      ))}
                    </select>
                  </label>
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
              <div className="system-stack">
                {data.accounts.map(account => (
                  <div className="system-preview flex flex-wrap items-center justify-between gap-3" key={account.id}>
                    <div>
                      <strong>{account.code} — {account.name_ar}</strong>
                      <p>{CATEGORY_LABELS[account.category] || account.category}{account.parent ? ` · ${account.parent.code} — ${account.parent.name_ar}` : ''}</p>
                      <small>{account.is_group ? 'حساب تجميعي' : 'حساب تفصيلي'} · {account.is_active ? 'فعال' : 'متوقف'}</small>
                    </div>
                    {canManage && <button className="system-button" type="button" disabled={busy} onClick={() => editAccount(account)}>تعديل</button>}
                  </div>
                ))}
              </div>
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
                    <p>{period.name} <span dir="ltr">({period.starts_on} — {period.ends_on})</span> · {period.is_open ? 'مفتوحة' : 'مقفلة'}</p>
                    {canManage && <div className="system-actions">
                      <button className="system-button" type="button" disabled={busy} onClick={() => togglePeriod(period)}>{period.is_open ? 'إقفال الفترة' : 'إعادة فتحها'}</button>
                      {period.is_open && <button className="system-button" type="button" disabled={busy} onClick={() => editPeriod(period, year.id)}>تعديل الفترة</button>}
                    </div>}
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
