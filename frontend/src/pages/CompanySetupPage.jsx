import { useCallback, useEffect, useState } from 'react'
import {
  addCompanyMember,
  bootstrapCompany,
  companyBootstrapStatus,
  companyMembers,
  companyMemberships,
  companySetup,
  completeCompanySetup,
  currentCompanyContext,
  eligibleCompanyUsers,
  removeCompanyMember,
  reviewCompanySetup,
  saveCompanySetupDraft,
  selectCompanyContext,
  updateCompanyMember,
} from '../services/api'

const EMPTY_PROFILE = {
  legal_name: '',
  trade_name: '',
  commercial_registration_number: '',
  phone: '',
  contact_email: '',
  address: '',
}

const ROLE_LABELS = {
  owner: 'مالك',
  setup_manager: 'مسؤول إعداد',
  hr: 'موارد بشرية',
  reviewer: 'مراجع',
  member: 'عضو',
}

function profileFrom(setup) {
  return Object.fromEntries(Object.keys(EMPTY_PROFILE).map(key => [key, setup.profile?.[key] ?? '']))
}

export default function CompanySetupPage() {
  const [bootstrapAvailable, setBootstrapAvailable] = useState(false)
  const [setup, setSetup] = useState(null)
  const [profile, setProfile] = useState(EMPTY_PROFILE)
  const [permissions, setPermissions] = useState([])
  const [memberships, setMemberships] = useState([])
  const [members, setMembers] = useState([])
  const [eligibleUsers, setEligibleUsers] = useState([])
  const [selectedCompany, setSelectedCompany] = useState('')
  const [newMember, setNewMember] = useState({ user_id: '', role: 'member', additional_permissions: [] })
  const [confirmCompletion, setConfirmCompletion] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')

  const acceptSetup = useCallback(async result => {
    setSetup(result.setup)
    setProfile(profileFrom(result.setup))
    setConfirmCompletion(false)
    const current = await currentCompanyContext()
    setPermissions(current.context.permissions || [])
    if (current.context.permissions?.includes('manage_company_members')) {
      const [memberResult, userResult] = await Promise.all([companyMembers(), eligibleCompanyUsers()])
      setMembers(memberResult.members)
      setEligibleUsers(userResult.users)
    } else {
      setMembers([])
      setEligibleUsers([])
    }
  }, [])

  const load = useCallback(async () => {
    setBusy(true)
    setError('')
    try {
      const status = await companyBootstrapStatus()
      setBootstrapAvailable(status.can_bootstrap)
      if (!status.company_exists) {
        setSetup(null)
        return
      }

      let result
      try {
        result = await companySetup()
      } catch (requestError) {
        if (requestError.status !== 403) throw requestError
        const available = await companyMemberships()
        setMemberships(available.memberships)
        if (available.memberships.length === 1) {
          await selectCompanyContext(available.memberships[0].company_id)
          result = await companySetup()
        } else if (available.memberships.length > 1) {
          return
        } else {
          throw new Error('لا توجد لك عضوية نشطة في المنشأة. اطلب من مالكها إضافتك.')
        }
      }
      await acceptSetup(result)
    } catch (requestError) {
      setError(requestError.message)
    } finally {
      setBusy(false)
    }
  }, [acceptSetup])

  useEffect(() => {
    let active = true
    companyBootstrapStatus()
      .then(async status => {
        if (!active) return
        setBootstrapAvailable(status.can_bootstrap)
        if (status.company_exists) await load()
      })
      .catch(requestError => { if (active) setError(requestError.message) })
    return () => { active = false }
  }, [load])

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

  const createFirstCompany = () => run(async () => {
    const result = await bootstrapCompany(profile)
    await acceptSetup(result)
    setBootstrapAvailable(false)
    setMessage('حُفظ ملف المنشأة كمسودة. أكمل البيانات ثم راجع الملخص قبل الاعتماد.')
  })

  const saveDraft = () => run(async () => {
    const result = await saveCompanySetupDraft({ ...profile, revision: setup.revision })
    setSetup(result.setup)
    setProfile(profileFrom(result.setup))
    setConfirmCompletion(false)
    setMessage('تم حفظ المسودة. ستحتاج إلى مراجعة الملخص مرة أخرى قبل الاعتماد.')
  })

  const review = () => run(async () => {
    const result = await reviewCompanySetup({ revision: setup.revision })
    setSetup(result.setup)
    setConfirmCompletion(false)
    setMessage('تم تسجيل مراجعة ملخص الإصدار الحالي.')
  })

  const complete = () => run(async () => {
    const result = await completeCompanySetup({ revision: setup.revision, confirmation: true })
    setSetup(result.setup)
    setConfirmCompletion(false)
    setMessage('اكتمل إعداد ملف المنشأة.')
  })

  const chooseCompany = () => run(async () => {
    await selectCompanyContext(selectedCompany)
    await load()
  })

  const refreshMembers = async () => {
    const [memberResult, userResult] = await Promise.all([companyMembers(), eligibleCompanyUsers()])
    setMembers(memberResult.members)
    setEligibleUsers(userResult.users)
  }

  const addMember = () => run(async () => {
    await addCompanyMember({
      user_id: Number(newMember.user_id),
      role: newMember.role,
      additional_permissions: newMember.additional_permissions,
    })
    setNewMember({ user_id: '', role: 'member', additional_permissions: [] })
    await refreshMembers()
    setMessage('أضيفت العضوية بصلاحيات الدور والاختيارات الإضافية داخل هذه المنشأة فقط.')
  })

  const updateMember = (id, body) => run(async () => {
    await updateCompanyMember(id, body)
    await refreshMembers()
  })

  const revokeMember = id => run(async () => {
    await removeCompanyMember(id)
    await refreshMembers()
    setMessage('ألغيت العضوية وسياقها النشط.')
  })

  const updateProfile = (key, value) => setProfile(previous => ({ ...previous, [key]: value }))
  const canEdit = permissions.includes('manage_company_setup') && setup?.status !== 'completed'
  const canReview = permissions.includes('review_company_setup') && setup?.status !== 'completed'
  const canComplete = permissions.includes('complete_company_setup')
  const canManageMembers = permissions.includes('manage_company_members')
  const profileDirty = setup && Object.keys(EMPTY_PROFILE).some(key => profile[key] !== (setup.profile[key] ?? ''))

  return (
    <main className="system-stack">
      <header className="system-panel system-stack">
        <h1 className="text-2xl font-bold">تهيئة المنشأة</h1>
        <p>ملف أولي للشركة القانونية، مستقل عن إعدادات المنصة والمطور.</p>
        <p className="system-alert">بيانات الموظفين والعقود والسلف والمعاملات الحالية لم تُربط بهذه المنشأة ولم تُرحّل تلقائيًا. لا تُستخدم هذه الشاشة لتفعيل تعدد الشركات أو الوظائف المالية والضريبية.</p>
      </header>

      {error && <p className="system-alert system-error" role="alert">{error}</p>}
      {message && <p className="system-alert" role="status">{message}</p>}
      {busy && <p className="system-panel" role="status">جارٍ تنفيذ الطلب…</p>}

      {memberships.length > 1 && !setup && (
        <section className="system-panel system-stack">
          <h2 className="text-lg font-bold">اختر منشأة من عضوياتك</h2>
          <label className="system-label">المنشأة
            <select className="system-input" value={selectedCompany} onChange={event => setSelectedCompany(event.target.value)}>
              <option value="">اختر</option>
              {memberships.map(item => <option key={item.company_id} value={item.company_id}>{item.company_name || 'اسم غير مكتمل'} — {ROLE_LABELS[item.role] || item.role}</option>)}
            </select>
          </label>
          <button type="button" className="system-button system-button-primary" disabled={busy || !selectedCompany} onClick={chooseCompany}>متابعة ضمن هذه العضوية</button>
        </section>
      )}

      {!setup && memberships.length <= 1 && bootstrapAvailable && (
        <section className="system-panel system-stack">
          <h2 className="text-lg font-bold">إنشاء مسودة المنشأة الأولى</h2>
          <p>يسمح الخادم بإنشاء منشأة واحدة فقط في هذا التثبيت. لا تُنشأ منشأة ثانية قبل اجتياز بوابة العزل.</p>
          <ProfileFields profile={profile} disabled={busy} onChange={updateProfile} />
          <button type="button" className="system-button system-button-primary" disabled={busy} onClick={createFirstCompany}>إنشاء المسودة</button>
        </section>
      )}

      {setup && (
        <>
          <section className="system-panel system-stack">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <h2 className="text-lg font-bold">بيانات المنشأة</h2>
              <span className="system-preview">الحالة: {({ draft: 'مسودة', reviewed: 'تمت مراجعة الملخص', completed: 'مكتمل' })[setup.status] || setup.status} — الإصدار {setup.revision}</span>
            </div>
            <ProfileFields profile={profile} disabled={busy || !canEdit} onChange={updateProfile} />
            {canEdit && <button type="button" className="system-button system-button-primary" disabled={busy} onClick={saveDraft}>حفظ المسودة</button>}
            <p>الاسم القانوني مطلوب لإكمال هذا الملف فقط؛ لا يعني ذلك تحققًا قانونيًا أو ضريبيًا. بقية الحقول اختيارية وغير موثقة من جهة رسمية.</p>
          </section>

          <section className="system-panel system-stack" aria-label="ملخص بيانات المنشأة">
            <h2 className="text-lg font-bold">ملخص بيانات المنشأة</h2>
            <dl className="system-grid">
              {Object.entries(profile).map(([key, value]) => <div className="system-preview" key={key}><dt>{FIELD_LABELS[key]}</dt><dd>{value || '—'}</dd></div>)}
            </dl>
            {profileDirty && <p className="system-alert">توجد تغييرات غير محفوظة؛ احفظ المسودة قبل مراجعة هذا الملخص أو إكمال الإعداد.</p>}
          </section>

          {canReview && (
            <section className="system-panel system-stack">
              <h2 className="text-lg font-bold">المراجعة والاعتماد</h2>
              <p>تُسجل المراجعة للإصدار الحالي. أي تعديل لاحق يعيد الحالة إلى مسودة ويلغي المراجعة السابقة.</p>
              <button type="button" className="system-button" disabled={busy || profileDirty || !profile.legal_name.trim()} onClick={review}>مراجعة الملخص</button>
              {setup.status === 'reviewed' && canComplete && (
                <label className="system-label">
                  <span><input type="checkbox" checked={confirmCompletion} onChange={event => setConfirmCompletion(event.target.checked)} /> راجعت الملخص وأوافق على إكمال ملف المنشأة</span>
                  <button type="button" className="system-button system-button-primary" disabled={busy || profileDirty || !confirmCompletion} onClick={complete}>اعتماد الإعداد</button>
                </label>
              )}
            </section>
          )}

          {canManageMembers && (
            <section className="system-panel system-stack">
              <h2 className="text-lg font-bold">عضويات المنشأة</h2>
              <p>الدور والصلاحيات أدناه محصوران بهذه المنشأة، ولا يغيران دور المستخدم العام في النظام.</p>
              {members.map(member => (
                <div className="system-preview flex flex-wrap items-center justify-between gap-3" key={member.id}>
                  <div><strong>{member.user.name}</strong><p dir="ltr">{member.user.email}</p><small>{member.permissions.join('، ')}</small></div>
                  <div className="flex flex-wrap items-center gap-2">
                    <select className="system-input" value={member.role} disabled={busy} aria-label={`دور ${member.user.name}`} onChange={event => updateMember(member.id, { role: event.target.value })}>
                      {Object.entries(ROLE_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                    </select>
                    <button className="system-button" type="button" disabled={busy || member.role === 'owner'} onClick={() => updateMember(member.id, { status: member.status === 'active' ? 'inactive' : 'active' })}>{member.status === 'active' ? 'تعطيل' : 'تفعيل'}</button>
                    <button className="system-button" type="button" disabled={busy || member.role === 'owner'} onClick={() => revokeMember(member.id)}>إلغاء العضوية</button>
                  </div>
                </div>
              ))}
              <div className="system-grid">
                <label className="system-label">حساب موجود
                  <select className="system-input" value={newMember.user_id} onChange={event => setNewMember(previous => ({ ...previous, user_id: event.target.value }))}>
                    <option value="">اختر مستخدمًا</option>
                    {eligibleUsers.map(item => <option key={item.id} value={item.id}>{item.name} — {item.email}</option>)}
                  </select>
                </label>
                <label className="system-label">الدور
                  <select className="system-input" value={newMember.role} onChange={event => setNewMember(previous => ({ ...previous, role: event.target.value }))}>
                    {Object.entries(ROLE_LABELS).filter(([role]) => role !== 'owner').map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                  </select>
                </label>
              </div>
              <fieldset className="system-preview system-stack">
                <legend className="font-bold">صلاحيات إضافية للدور</legend>
                <p>صلاحيات الدور الأساسية تُمنح تلقائيًا. اختر هنا صلاحيات إضافية لهذا العضو ضمن المنشأة.</p>
                <div className="system-grid max-h-72 overflow-y-auto">
                  {permissions.map(permission => (
                    <label className="system-label flex items-start gap-2" key={permission}>
                      <input
                        type="checkbox"
                        checked={newMember.additional_permissions.includes(permission)}
                        disabled={busy}
                        onChange={event => setNewMember(previous => ({
                          ...previous,
                          additional_permissions: event.target.checked
                            ? [...previous.additional_permissions, permission]
                            : previous.additional_permissions.filter(item => item !== permission),
                        }))}
                      />
                      <span dir="ltr" className="break-all">{permission}</span>
                    </label>
                  ))}
                </div>
              </fieldset>
              <button type="button" className="system-button system-button-primary" disabled={busy || !newMember.user_id} onClick={addMember}>إضافة عضو</button>
            </section>
          )}
        </>
      )}
    </main>
  )
}

const FIELD_LABELS = {
  legal_name: 'الاسم القانوني',
  trade_name: 'الاسم التجاري',
  commercial_registration_number: 'رقم السجل التجاري (اختياري)',
  phone: 'الهاتف (اختياري)',
  contact_email: 'البريد الإلكتروني (اختياري)',
  address: 'العنوان (اختياري)',
}

function ProfileFields({ profile, disabled, onChange }) {
  return (
    <div className="system-grid">
      {Object.entries(FIELD_LABELS).map(([key, label]) => (
        <label className="system-label" key={key}>{label}
          {key === 'address'
            ? <textarea className="system-input" rows={3} maxLength={2000} value={profile[key]} disabled={disabled} onChange={event => onChange(key, event.target.value)} />
            : <input className="system-input" type={key === 'contact_email' ? 'email' : 'text'} maxLength={key === 'commercial_registration_number' ? 64 : 255} value={profile[key]} disabled={disabled} onChange={event => onChange(key, event.target.value)} />}
        </label>
      ))}
    </div>
  )
}
