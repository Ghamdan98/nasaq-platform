import { useState } from 'react'
import {
  downloadAccountingFinancialPosition,
  downloadAccountingIncomeStatement,
  getAccountingFinancialPosition,
  getAccountingIncomeStatement,
} from '../services/api'
import { hasUserPermission } from '../utils/permissions'
import { currentYearStartForInput, todayForInput } from '../utils/dates'
import { saveDownload } from '../utils/employees'
import AccountingReportHeader from '../components/accounting/AccountingReportHeader'

function StatementRows({ rows }) {
  return (
    <tbody>
      {rows.map(row => (
        <tr key={row.id} className="border-t border-slate-200">
          <th scope="row" className="p-3 text-right">
            <span className="inline-block" style={{ paddingInlineStart: `${row.level * 18}px` }}>
              <span className="ml-2 font-mono text-xs text-slate-500">{row.code}</span>
              {row.name_ar}
            </span>
          </th>
          <td className="whitespace-nowrap p-3 text-left tabular-nums">{row.amount}</td>
        </tr>
      ))}
      {rows.length === 0 && (
        <tr><td colSpan={2} className="p-5 text-center text-slate-500">لا توجد أرصدة مسجلة لهذا القسم.</td></tr>
      )}
    </tbody>
  )
}

export default function AccountingFinancialStatementsPage({ user }) {
  const canView = hasUserPermission(user, 'view_accounting_journals')
    || hasUserPermission(user, 'manage_accounting_journals')
  const [statement, setStatement] = useState('position')
  const [asOfDate, setAsOfDate] = useState(todayForInput)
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
      setReport(statement === 'position'
        ? await getAccountingFinancialPosition(asOfDate)
        : await getAccountingIncomeStatement(fromDate, toDate))
    } catch (requestError) {
      setError(requestError.message)
    } finally {
      setBusy(false)
    }
  }

  if (!canView) {
    return <p className="system-panel" role="alert">ليس لديك صلاحية عرض القوائم المالية.</p>
  }

  return (
    <section className="system-panel space-y-5">
      <header>
        <h2 className="text-xl font-bold">القوائم المالية</h2>
        <p className="mt-1 text-sm text-slate-600">عرض أولي مبني على القيود المرحّلة وتصنيف دليل الحسابات.</p>
      </header>

      <form className="flex flex-wrap items-end gap-3" onSubmit={submit}>
        <label className="grid gap-1 text-sm font-medium">
          القائمة
          <select value={statement} onChange={event => { setStatement(event.target.value); setReport(null); setError('') }} className="rounded-lg border border-slate-300 bg-white px-3 py-2">
            <option value="position">قائمة المركز المالي</option>
            <option value="income">قائمة الدخل</option>
          </select>
        </label>
        {statement === 'position' ? (
          <label className="grid gap-1 text-sm font-medium">
            حتى تاريخ
            <input required type="date" value={asOfDate} onChange={event => { setAsOfDate(event.target.value); setReport(null); setMessage('') }} className="rounded-lg border border-slate-300 px-3 py-2" />
          </label>
        ) : (
          <>
            <label className="grid gap-1 text-sm font-medium">
              من تاريخ
              <input required type="date" value={fromDate} onChange={event => { setFromDate(event.target.value); setReport(null); setMessage('') }} className="rounded-lg border border-slate-300 px-3 py-2" />
            </label>
            <label className="grid gap-1 text-sm font-medium">
              إلى تاريخ
              <input required type="date" value={toDate} onChange={event => { setToDate(event.target.value); setReport(null); setMessage('') }} className="rounded-lg border border-slate-300 px-3 py-2" />
            </label>
          </>
        )}
        <button type="submit" disabled={busy} className="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 disabled:opacity-60">
          {busy ? 'جارٍ إعداد القائمة…' : 'عرض القائمة'}
        </button>
      </form>

      {error && <p className="rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{error}</p>}
      {message && <p className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800" role="status">{message}</p>}

      {report && (
        <div className="accounting-report space-y-4">
          <AccountingReportHeader
            header={report.header}
            title={statement === 'position' ? 'قائمة المركز المالي' : 'قائمة الدخل'}
            period={statement === 'position'
              ? { 'حتى تاريخ': report.as_of_date }
              : { 'من تاريخ': report.from_date, 'إلى تاريخ': report.to_date }}
          />
          <div className="accounting-report-actions no-print flex flex-wrap gap-2">
            <button type="button" className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold" onClick={() => window.print()}>طباعة القائمة</button>
            {['xlsx', 'pdf'].map(format => (
              <button
                key={format}
                type="button"
                disabled={busy}
                className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold"
                onClick={async () => {
                  setBusy(true); setError(''); setMessage('')
                  try {
                    const download = statement === 'position'
                      ? downloadAccountingFinancialPosition(report.as_of_date, format)
                      : downloadAccountingIncomeStatement(report.from_date, report.to_date, format)
                    saveDownload(await download)
                    setMessage(format === 'xlsx' ? 'تم تنزيل ملف Excel بنجاح.' : 'تم تنزيل ملف PDF بنجاح.')
                  } catch (requestError) { setError(requestError.message) } finally { setBusy(false) }
                }}
              >
                {format === 'xlsx' ? 'تصدير Excel' : 'تصدير PDF'}
              </button>
            ))}
          </div>
          <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{report.notice}</p>
          {statement === 'position' ? (
            <>
              <p className="text-sm text-slate-600">حتى تاريخ {report.as_of_date}</p>
              {[
                ['الأصول', 'assets', report.sections.assets],
                ['الالتزامات', 'liabilities', report.sections.liabilities],
                ['حقوق الملكية', 'equity', report.sections.equity],
              ].map(([title, key, rows]) => (
                <section key={key} className="overflow-x-auto rounded-lg border border-slate-200">
                  <header className="bg-slate-100 p-3 font-bold">{title}</header>
                  <table className="w-full text-sm"><StatementRows rows={rows} /></table>
                  <div className="border-t bg-slate-50 p-3 text-left font-bold">الإجمالي: {report.totals[key]}</div>
                </section>
              ))}
              <div className={`rounded-lg p-3 font-semibold ${report.totals.is_balanced ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'}`}>
                الالتزامات وحقوق الملكية: {report.totals.liabilities_and_equity} · الفرق: {report.totals.difference}
              </div>
            </>
          ) : (
            <section className="overflow-x-auto rounded-lg border border-slate-200">
              <header className="bg-slate-100 p-3 font-bold">قائمة الدخل للفترة {report.from_date} — {report.to_date}</header>
              <table className="w-full text-sm">
                <thead><tr><th className="p-3 text-right">الإيرادات</th><th /></tr></thead>
                <StatementRows rows={report.sections.revenue} />
                <tfoot><tr className="border-t-2 bg-slate-50"><th className="p-3 text-right">إجمالي الإيرادات</th><td className="p-3 text-left font-bold">{report.totals.revenue}</td></tr></tfoot>
              </table>
              <table className="w-full text-sm">
                <thead><tr><th className="p-3 text-right">المصروفات</th><th /></tr></thead>
                <StatementRows rows={report.sections.expense} />
                <tfoot><tr className="border-t-2 bg-slate-50"><th className="p-3 text-right">إجمالي المصروفات</th><td className="p-3 text-left font-bold">{report.totals.expense}</td></tr></tfoot>
              </table>
              <div className={`p-4 text-left text-lg font-bold ${report.totals.is_profit ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'}`}>
                صافي الدخل: {report.totals.net_income}
              </div>
            </section>
          )}
        </div>
      )}
    </section>
  )
}
