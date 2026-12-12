import { useState } from 'react'
import { downloadAccountingTrialBalance, getAccountingTrialBalance } from '../services/api'
import { hasUserPermission } from '../utils/permissions'
import { currentYearStartForInput, todayForInput } from '../utils/dates'
import { saveDownload } from '../utils/employees'
import AccountingReportHeader from '../components/accounting/AccountingReportHeader'

const COLUMNS = [
  ['opening_debit', 'الافتتاحي مدين'],
  ['opening_credit', 'الافتتاحي دائن'],
  ['period_debit', 'حركة مدين'],
  ['period_credit', 'حركة دائن'],
  ['closing_debit', 'الختامي مدين'],
  ['closing_credit', 'الختامي دائن'],
]

export default function AccountingTrialBalancePage({ user, onNavigate }) {
  const canView = hasUserPermission(user, 'view_accounting_journals')
    || hasUserPermission(user, 'manage_accounting_journals')
  const [fromDate, setFromDate] = useState(currentYearStartForInput)
  const [toDate, setToDate] = useState(todayForInput)
  const [report, setReport] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')

  const submit = async event => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setMessage('')
    setReport(null)
    try {
      setReport(await getAccountingTrialBalance(fromDate, toDate))
    } catch (requestError) {
      setError(requestError.message)
    } finally {
      setBusy(false)
    }
  }

  if (!canView) {
    return <p className="system-panel" role="alert">ليس لديك صلاحية عرض ميزان المراجعة.</p>
  }

  return (
    <section className="system-panel space-y-5">
      <header>
        <h2 className="text-xl font-bold">ميزان المراجعة</h2>
        <p className="mt-1 text-sm text-slate-600">
          يعرض الأرصدة والحركات المسجلة في دفتر الأستاذ من القيود المرحلة فقط. المسودات والقيود غير المرحلة مستبعدة.
        </p>
      </header>

      <form className="flex flex-wrap items-end gap-3" onSubmit={submit}>
        <label className="grid gap-1 text-sm font-medium">
          من تاريخ
          <input
            required
            type="date"
            value={fromDate}
            onChange={event => { setFromDate(event.target.value); setReport(null); setMessage('') }}
            className="rounded-lg border border-slate-300 px-3 py-2"
          />
        </label>
        <label className="grid gap-1 text-sm font-medium">
          إلى تاريخ
          <input
            required
            type="date"
            value={toDate}
            onChange={event => { setToDate(event.target.value); setReport(null); setMessage('') }}
            className="rounded-lg border border-slate-300 px-3 py-2"
          />
        </label>
        <button
          type="submit"
          disabled={busy}
          className="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:opacity-60"
        >
          {busy ? 'جارٍ إعداد التقرير…' : 'عرض التقرير'}
        </button>
      </form>

      {error && <p className="rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{error}</p>}
      {message && <p className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800" role="status">{message}</p>}

      {report && (
        <div className="accounting-report space-y-3">
          <AccountingReportHeader
            header={report.header}
            title="ميزان المراجعة"
            period={{ 'من تاريخ': report.from_date, 'إلى تاريخ': report.to_date }}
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
                    saveDownload(await downloadAccountingTrialBalance(report.from_date, report.to_date, format))
                    setMessage(format === 'xlsx' ? 'تم تنزيل تقرير Excel بنجاح.' : 'تم تنزيل تقرير PDF بنجاح.')
                  } catch (requestError) {
                    setError(requestError.message)
                  } finally { setBusy(false) }
                }}
              >
                {format === 'xlsx' ? 'تصدير Excel' : 'تصدير PDF'}
              </button>
            ))}
          </div>
          <div className={`rounded-lg p-3 text-sm font-semibold ${report.totals.is_balanced ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'}`} role="status">
            {report.totals.is_balanced
              ? 'إجمالي الأرصدة الختامية متوازن.'
              : 'الأرصدة الختامية غير متوازنة؛ راجع القيود المرحلة ومصدر الأرصدة.'}
            <span className="mr-2 font-normal">{report.from_date} — {report.to_date}</span>
          </div>
          <div className="overflow-x-auto rounded-lg border border-slate-200">
            <table className="min-w-[900px] w-full border-collapse text-sm">
              <caption className="sr-only">ميزان المراجعة للفترة المحددة</caption>
              <thead className="bg-slate-100 text-right">
                <tr>
                  <th scope="col" className="p-3">الحساب</th>
                  {COLUMNS.map(([, label]) => <th key={label} scope="col" className="whitespace-nowrap p-3 text-left">{label}</th>)}
                </tr>
              </thead>
              <tbody>
                {report.accounts.map(account => (
                  <tr key={account.id} className={`border-t border-slate-200 ${account.is_group ? 'bg-slate-50 font-semibold' : ''}`}>
                    <th scope="row" className="p-3 text-right">
                      <div className="flex min-w-0 items-center gap-2" style={{ paddingInlineStart: `${account.level * 18}px` }}>
                        <span className="shrink-0 font-mono text-xs text-slate-500">{account.code}</span>
                        <span className="min-w-0 break-words">{account.name_ar}</span>
                        {!account.is_active && <span className="shrink-0 text-xs font-normal text-amber-700">غير نشط</span>}
                      </div>
                      {!account.is_group && (
                        <button
                          type="button"
                          onClick={() => onNavigate?.(`/accounting/reports/general-ledger?${new URLSearchParams({ account_id: String(account.id), from_date: report.from_date, to_date: report.to_date })}`)}
                          className="mt-1 text-xs font-semibold text-blue-700 underline-offset-2 hover:underline"
                        >
                          عرض دفتر الحساب
                        </button>
                      )}
                    </th>
                    {COLUMNS.map(([key]) => (
                      <td key={key} className="whitespace-nowrap p-3 text-left tabular-nums">{account[key]}</td>
                    ))}
                  </tr>
                ))}
              </tbody>
              <tfoot className="border-t-2 border-slate-400 bg-slate-100 font-bold">
                <tr>
                  <th scope="row" className="p-3 text-right">الإجمالي</th>
                  {COLUMNS.map(([key]) => (
                    <td key={key} className="whitespace-nowrap p-3 text-left tabular-nums">{report.totals[key]}</td>
                  ))}
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
      )}
    </section>
  )
}
