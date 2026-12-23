import { useState } from 'react'
import {
  BookOpen,
  BriefcaseBusiness,
  ChevronDown,
  Settings,
  Users,
} from 'lucide-react'
import { advancePermission } from '../../utils/advances'
import { canAccessFinance } from '../../utils/permissions'
import { useSystemSettings } from '../../system/SystemSettingsContext'
import { BrandLogo } from '../../system/Brand'

const ACCOUNTING_PERMISSIONS = [
  'view_accounting_setup',
  'manage_accounting_setup',
  'view_accounting_journals',
  'manage_accounting_journals',
]
const JOURNAL_PERMISSIONS = ['view_accounting_journals', 'manage_accounting_journals']

function getNavigationModules(user) {
  const isApplicationUser = user?.role !== 'developer'
  const hasAnyPermission = permissions => user?.effective_permissions?.some(permission => permissions.includes(permission))
  const canDevelop = ['admin', 'developer'].includes(user?.role) && user.effective_permissions?.includes('manage-system-settings')

  const modules = [
    {
      id: 'accounting',
      label: 'المحاسبة',
      icon: BookOpen,
      items: [
        { label: 'دليل الحسابات والفترات', page: 'accounting/setup', visible: isApplicationUser && hasAnyPermission(ACCOUNTING_PERMISSIONS) },
        { label: 'القيود اليومية', page: 'accounting/journals', visible: isApplicationUser && hasAnyPermission(JOURNAL_PERMISSIONS) },
        { label: 'الأرصدة الافتتاحية', page: 'accounting/opening-balances', visible: isApplicationUser && hasAnyPermission(JOURNAL_PERMISSIONS) },
        { label: 'ميزان المراجعة', page: 'accounting/reports/trial-balance', visible: isApplicationUser && hasAnyPermission(JOURNAL_PERMISSIONS) },
        { label: 'دفتر الأستاذ العام', page: 'accounting/reports/general-ledger', visible: isApplicationUser && hasAnyPermission(JOURNAL_PERMISSIONS) },
        { label: 'القوائم المالية', page: 'accounting/reports/financial-statements', visible: isApplicationUser && hasAnyPermission(JOURNAL_PERMISSIONS) },
      ],
    },
    {
      id: 'financial-operations',
      label: 'العمليات المالية',
      icon: BriefcaseBusiness,
      items: [
        { label: 'حاسبة المخالصة', page: 'calculator', visible: isApplicationUser },
        { label: 'سجل المعاملات', page: 'transactions', visible: isApplicationUser },
        { label: 'السلف', page: 'advances', visible: isApplicationUser && advancePermission(user, 'view_advances') },
        { label: 'المراجعة المالية', page: 'financial-review', visible: isApplicationUser && canAccessFinance(user) },
      ],
    },
    {
      id: 'human-resources',
      label: 'الموارد البشرية',
      icon: Users,
      items: [
        { label: 'الموظفون', page: 'employees', visible: isApplicationUser },
      ],
    },
    {
      id: 'system-management',
      label: 'إدارة النظام',
      icon: Settings,
      items: [
        { label: 'تهيئة المنشأة', page: 'company/setup', visible: isApplicationUser },
        { label: 'التهيئة المالية', page: 'company/financial-setup', visible: isApplicationUser && user?.effective_permissions?.includes('view_financial_setup') },
        { label: 'المستخدمون والصلاحيات', page: 'users', visible: isApplicationUser && user?.role === 'admin' },
        { label: 'إدارة البيانات', page: 'data-management', visible: isApplicationUser && user?.effective_permissions?.includes('manage_data') },
        { label: 'إعدادات المطور', page: 'developer/settings', visible: canDevelop },
      ],
    },
  ]

  return modules
    .map(module => ({ ...module, items: module.items.filter(item => item.visible) }))
    .filter(module => module.items.length > 0)
}

export default function AppSidebar({ currentPage, onNavigate, user }) {
  const { settings } = useSystemSettings()
  const modules = getNavigationModules(user)
  const activeModule = modules.find(module => module.items.some(item => item.page === currentPage))
  const activeModuleId = activeModule?.id
  const [moduleExpansion, setModuleExpansion] = useState({})

  const toggleModule = moduleId => {
    const expanded = moduleExpansion[moduleId] ?? (moduleId === activeModuleId)
    setModuleExpansion(previous => ({ ...previous, [moduleId]: !expanded }))
  }

  return (
    <aside className="system-sidebar flex w-full flex-col rounded-[28px] bg-slate-950 px-3 py-4 text-slate-100 shadow-xl shadow-slate-900/15 lg:sticky lg:top-6 lg:max-h-[calc(100vh-3rem)] lg:w-[280px] lg:flex-none lg:self-start lg:overflow-y-auto">
      <div className="mb-5 flex items-center gap-3 px-2">
        <BrandLogo variant="sidebar_logo" />
        <div className="min-w-0">
          <p className="truncate text-[10px] font-semibold tracking-[0.12em] text-slate-400">{settings['branding.short_name']}</p>
          <h1 className="truncate text-base font-bold text-white">{settings['branding.name_en']}</h1>
        </div>
      </div>

      <p className="mb-2 px-3 text-xs font-semibold text-slate-400">التنقل حسب الوحدة</p>
      <nav className="space-y-1.5" aria-label="التنقل الرئيسي">
        {modules.map(({ id, label, icon: Icon, items }) => {
          const expanded = moduleExpansion[id] ?? (id === activeModuleId)
          const active = id === activeModuleId
          const panelId = `navigation-group-${id}`

          return (
            <section key={id} className="rounded-2xl">
              <button
                type="button"
                aria-expanded={expanded}
                aria-controls={panelId}
                aria-current={active ? 'location' : undefined}
                onClick={() => toggleModule(id)}
                className={`flex w-full items-center justify-between gap-3 rounded-2xl px-3 py-3 text-right text-sm font-bold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-300 focus-visible:ring-offset-2 focus-visible:ring-offset-slate-950 ${
                  active
                    ? 'bg-blue-500/15 text-blue-100'
                    : 'text-slate-200 hover:bg-slate-800 hover:text-white'
                }`}
              >
                <span className="flex min-w-0 items-center gap-3">
                  <Icon aria-hidden="true" className={`h-4 w-4 shrink-0 ${active ? 'text-blue-300' : 'text-slate-400'}`} />
                  <span className="truncate">{label}</span>
                </span>
                <span className="flex shrink-0 items-center gap-2">
                  {active && <span className="text-[10px] font-medium text-blue-200">الوحدة الحالية</span>}
                  <ChevronDown aria-hidden="true" className={`h-4 w-4 transition-transform ${expanded ? 'rotate-180' : ''}`} />
                </span>
              </button>

              <div id={panelId} hidden={!expanded} className="mt-1 space-y-1 border-r border-slate-700/80 py-1 pr-3">
                {items.map(({ label: itemLabel, page }) => {
                  const itemActive = page === currentPage
                  return (
                    <button
                      key={page}
                      type="button"
                      onClick={() => onNavigate?.(`/${page}`)}
                      aria-current={itemActive ? 'page' : undefined}
                      className={`flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-right text-sm transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-300 focus-visible:ring-offset-2 focus-visible:ring-offset-slate-950 ${
                        itemActive
                          ? 'bg-blue-600 text-white shadow-sm shadow-blue-950/30'
                          : 'text-slate-300 hover:bg-slate-800 hover:text-white'
                      }`}
                    >
                      {itemActive && <span aria-hidden="true" className="h-1.5 w-1.5 shrink-0 rounded-full bg-white" />}
                      <span>{itemLabel}</span>
                    </button>
                  )
                })}
              </div>
            </section>
          )
        })}
      </nav>

      <div className="mt-5 rounded-2xl border border-slate-800 bg-slate-900/80 p-3 lg:mt-auto">
        <p className="text-[10px] font-semibold tracking-[0.12em] text-slate-400">حالة النظام</p>
        <div className="mt-2 flex items-center justify-between gap-2">
          <span className="text-sm text-slate-200">مؤشرات التشغيل</span>
          <span className="rounded-full bg-emerald-500/15 px-2 py-1 text-[10px] font-semibold text-emerald-300 ring-1 ring-emerald-500/30">
            غير متحقق
          </span>
        </div>
      </div>
    </aside>
  )
}
