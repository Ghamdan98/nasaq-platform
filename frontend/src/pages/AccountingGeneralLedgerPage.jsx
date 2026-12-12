import { useEffect, useMemo, useState } from 'react'
import { accountingSetup, downloadAccountingGeneralLedger, getAccountingGeneralLedger } from '../services/api'
import { hasUserPermission } from '../utils/permissions'
import { currentYearStartForInput, todayForInput } from '../utils/dates'
import { saveDownload } from '../utils/employees'
import AccountingReportHeader from '../components/accounting/AccountingReportHeader'

const AMOUNT_COLUMNS = [
  ['debit', 'مدين'],
  ['credit', 'دائن'],
  ['balance_debit', 'الرصيد مدين'],
  ['balance_credit', 'الرصيد دائن'],
]

function initialFilters(initialQuery = '') {
  const query = new URLSearchParams(initialQuery)
  return {
    account_id: query.get('account_id') || '',
    from_date: query.get('from_date') || currentYearStartForInput(),
    to_date: query.get('to_date') || todayForInput(),
  }
}

export default function AccountingGeneralLedgerPage({ user, initialQuery = '', onNavigate }) {
  const canView = hasUserPermission(user, 'view_accounting_journals')
    || hasUserPermission(user, 'manage_accounting_journals')
  const [filters, setFilters] = useState(() => initialFilters(initialQuery))
  const [accounts, setAccounts] = useState([])
  const [report, setReport] = useState(null)
  const [page, setPage] = useState(1)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')

  const accountOptions = useMemo(
    () => accounts.filter(account => !account.is_group).sort((left, right) => left.code.localeCompare(right.code)),
    [accounts],
  )

  useEffect(() => {
    let active = true
    accountingSetup()
      .then(result => {
        if (active) setAccounts(result.accounts || [])
      })
      .catch(requestError => {
        if (active) setError(requestError.message)
      })
    return () => { active = false }
  }, [])

  const loadReport = async (event, requestedPage = 1) => {
    event?.preventDefault()
    setBusy(true)
    setError('')
    setMessage('')
    try {
      const result = await getAccountingGeneralLedger({ ...filters, page: requestedPage })
      setReport(result)
      setPage(requestedPage)
    } catch (requestError) {
      setReport(null)
      setError(requestError.message)
    } finally {
      setBusy(false)
    }
  }

  if (!canView) {
    return <p className="system-panel" role="alert">ليس لديك صلاحية عرض دفتر الأستاذ.</p>
  }

  return (
    <section className="system-panel space-y-5">
      <header>
        <h2 className="text-xl font-bold">دفتر الأستاذ العام</h2>
        <p className="mt-1 text-sm text-slate-600">
          يعرض الحركات المرحلة لحساب واحد مع الرصيد الجاري، مرتبة حسب التاريخ ورقم القيد.
        </p>
      </header>

      <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="note">
        العملة غير مبيّنة هنا؛ بنود الأستاذ الحالية لا تحفظ رمز عملة مستقلًا. لا تعتمد التقرير كمتعدد العملات قبل اعتماد إعداد العملة.
      </p>

      <form className="flex flex-wrap items-end gap-3" onSubmit={event => loadReport(event, 1)}>
        <label className="grid min-w-64 gap-1 text-sm font-medium">
          الحساب
          <select
            required
            value={filters.account_id}
            onChange={event => { setFilters(previous => ({ ...previous, account_id: event.target.value })); setReport(null); setMessage('') }}
            className="rounded-lg border border-slate-300 bg-white px-3 py-2"
          >
            <option value="">اختر الحساب</option>
            {accountOptions.map(account => (
              <option key={account.id} value={account.id}>
                {account.code} — {account.name_ar}{account.is_group ? ' (تجميعي)' : ''}
              </option>
            ))}
          </select>
        </label>
        <label className="grid gap-1 text-sm font-medium">
          من تاريخ
          <input required type="date" value={filters.from_date} onChange={event => { setFilters(previous => ({ ...previous, from_date: event.target.value })); setReport(null); setMessage('') }} className="rounded-lg border border-slate-300 px-3 py-2" />
        </label>
        <label className="grid gap-1 text-sm font-medium">
          إلى تاريخ
          <input required type="date" value={filters.to_date} onChange={event => { setFilters(previous => ({ ...previous, to_date: event.target.value })); setReport(null); setMessage('') }} className="rounded-lg border border-slate-300 px-3 py-2" />
        </label>
        <button type="submit" disabled={busy} className="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:opacity-60">
          {busy ? 'جارٍ إعداد التقرير…' : 'عرض دفتر الأستاذ'}
        </button>
      </form>

      {error && <p className="rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{error}</p>}
      {message && <p className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800" role="status">{message}</p>}

      {report && (
        <div className="accounting-report space-y-4">
          <AccountingReportHeader
            header={report.header}
            title="دفتر الأستاذ العام"
            period={{
              'الحساب': `${report.account.code} — ${report.account.name_ar}`,
              'من تاريخ': report.from_date,
              'إلى تاريخ': report.to_date,
            }}
          />
          <div className="accounting-report-actions no-print flex flex-wrap gap-2">
            <button type="button" className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold" onClick={() => window.print()}>طباعة التقرير</button>
            {['xlsx', 'pdf'].map(format => (
              <button
                key={format}
                type="button"
                disabled={busy}
                className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold"
                onClick={async () => {
                  setBusy(true); setError(''); setMessage('')
                  try {
                    saveDownload(await downloadAccountingGeneralLedger({ ...filters, page: page }, format))
                    setMessage(format === 'xlsx' ? 'تم تنزيل تقرير Excel بنجاح.' : 'تم تنزيل تقرير PDF بنجاح.')
                  } catch (requestError) { setError(requestError.message) } finally { setBusy(false) }
                }}
              >
                {format === 'xlsx' ? 'تصدير Excel' : 'تصدير PDF'}
              </button>
            ))}
          </div>
          <div className="rounded-lg bg-slate-50 p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h3 className="font-bold">{report.account.code} — {report.account.name_ar}</h3>
                <p className="text-sm text-slate-600">{report.from_date} — {report.to_date}</p>
              </div>
              <button type="button" onClick={() => onNavigate?.('/accounting/reports/trial-balance')} className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold hover:bg-slate-100">
                العودة إلى ميزان المراجعة
              </button>
            </div>
            <dl className="mt-4 grid gap-3 text-sm sm:grid-cols-3">
              <div><dt className="text-slate-600">رصيد أول المدة</dt><dd className="font-semibold">مدين {report.opening_debit} · دائن {report.opening_credit}</dd></div>
              <div><dt className="text-slate-600">حركة الفترة</dt><dd className="font-semibold">مدين {report.period_debit} · دائن {report.period_credit}</dd></div>
              <div><dt className="text-slate-600">رصيد آخر المدة</dt><dd className="font-semibold">مدين {report.closing_debit} · دائن {report.closing_credit}</dd></div>
            </dl>
          </div>

          <div className="overflow-x-auto rounded-lg border border-slate-200">
            <table className="min-w-[900px] w-full border-collapse text-sm">
              <caption className="sr-only">حركات دفتر الأستاذ للحساب المحدد</caption>
              <thead className="bg-slate-100 text-right">
                <tr>
                  <th scope="col" className="p-3">التاريخ</th>
                  <th scope="col" className="p-3">رقم القيد</th>
                  <th scope="col" className="p-3">المرجع والوصف</th>
                  {AMOUNT_COLUMNS.map(([, label]) => <th key={label} scope="col" className="whitespace-nowrap p-3 text-left">{label}</th>)}
                </tr>
              </thead>
              <tbody>
                {report.lines.map(line => (
                  <tr key={line.id} className="border-t border-slate-200">
                    <td className="whitespace-nowrap p-3">{line.entry_date}</td>
                    <td className="whitespace-nowrap p-3 font-mono">
                      <button type="button" onClick={() => onNavigate?.(`/accounting/journals?entry_id=${encodeURIComponent(line.journal_entry_id)}`)} className="font-semibold text-blue-700 underline-offset-2 hover:underline">
                        {line.entry_number ?? '—'}
                      </button>
                    </td>
                    <td className="min-w-64 p-3">
                      <div>{line.reference || line.description || '—'}</div>
                      {line.reference && line.description && <div className="text-xs text-slate-500">{line.description}</div>}
                      {(line.is_reversal || line.is_reversed_entry) && <span className="text-xs font-semibold text-amber-700">{line.is_reversal ? 'قيد عكسي' : 'تم عكسه'}</span>}
                    </td>
                    {AMOUNT_COLUMNS.map(([key]) => <td key={key} className="whitespace-nowrap p-3 text-left tabular-nums">{line[key]}</td>)}
                  </tr>
                ))}
                {report.lines.length === 0 && <tr><td colSpan={7} className="p-6 text-center text-slate-500">لا توجد حركات مرحلة لهذا الحساب ضمن الفترة.</td></tr>}
              </tbody>
            </table>
          </div>

          <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
            <p>صفحة {report.pagination.page} من {report.pagination.last_page} · {report.pagination.total} حركة</p>
            <div className="flex gap-2">
              <button type="button" disabled={busy || page <= 1} onClick={() => loadReport(null, page - 1)} className="rounded-lg border border-slate-300 px-3 py-2 disabled:opacity-50">السابق</button>
              <button type="button" disabled={busy || page >= report.pagination.last_page} onClick={() => loadReport(null, page + 1)} className="rounded-lg border border-slate-300 px-3 py-2 disabled:opacity-50">التالي</button>
            </div>
          </div>
        </div>
      )}
    </section>
  )
}
