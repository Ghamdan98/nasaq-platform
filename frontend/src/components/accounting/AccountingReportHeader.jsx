import { formatDate } from '../../utils/dates'

export default function AccountingReportHeader({ header, title, period }) {
  const company = header?.company || {}
  const companyName = company.trade_name || company.legal_name
  return (
    <header className="accounting-report-header border-b-2 border-blue-700 pb-4">
      <div className="flex items-start justify-between gap-4">
        <div>
          {companyName && <p className="text-lg font-black text-blue-900">{companyName}</p>}
          {company.commercial_registration_number && <p className="text-sm text-slate-600">السجل التجاري: {company.commercial_registration_number}</p>}
          {company.phone && <p className="text-sm text-slate-600">الهاتف: {company.phone}</p>}
          {company.contact_email && <p className="text-sm text-slate-600" dir="ltr">{company.contact_email}</p>}
          {company.address && <p className="text-sm text-slate-600">{company.address}</p>}
          <h1 className="mt-3 text-2xl font-black text-slate-900">{title}</h1>
        </div>
        {header?.logo_url && (
          <img src={header.logo_url} alt="شعار المنشأة" className="h-16 w-auto object-contain" />
        )}
      </div>
      {period && (
        <dl className="mt-3 grid gap-2 rounded-lg bg-slate-50 p-3 text-sm sm:grid-cols-2">
          {Object.entries(period).map(([label, value]) => (
            <div key={label} className="flex gap-2">
              <dt className="text-slate-500">{label}:</dt>
              <dd className="font-semibold">{/^\d{4}-\d{2}-\d{2}$/.test(value) ? formatDate(value) : value}</dd>
            </div>
          ))}
        </dl>
      )}
    </header>
  )
}
