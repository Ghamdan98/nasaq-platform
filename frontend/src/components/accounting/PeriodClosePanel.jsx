import { useEffect, useRef, useState } from 'react'
import {
  accountingPeriodCloseChecklist,
  accountingPeriodCloseRequests,
  approveAccountingPeriodCloseRequest,
  cancelAccountingPeriodCloseRequest,
  createAccountingPeriodCloseRequest,
  rejectAccountingPeriodCloseRequest,
} from '../../services/api'

const PERIOD_STATUS_LABELS = {
  open: 'مفتوحة',
  closing_review: 'قيد مراجعة الإقفال',
  closed: 'مقفلة',
}

const ACTION_LABELS = { close: 'إقفال', reopen: 'إعادة فتح' }

function periodStatus(period) {
  return period.status || (period.is_open ? 'open' : 'closed')
}

function ChecklistView({ checklist }) {
  if (!checklist) return null
  return (
    <ul className="system-stack text-sm">
      {checklist.checks.map(check => (
        <li
          key={check.key}
          className={check.passed ? 'text-emerald-700' : check.severity === 'blocking' ? 'system-alert system-error' : 'system-alert'}
        >
          {check.passed ? '✓ ' : check.severity === 'blocking' ? '✗ مانع: ' : '! تنبيه: '}
          {check.message}
          {!check.passed && check.count > 1 ? ` (${check.count})` : ''}
        </li>
      ))}
    </ul>
  )
}

/** Per-period status badge and "request close / reopen" action, with the server checklist shown first. */
export function PeriodCloseAction({ period, canRequest, hasPendingRequest, busy, onDone, onError }) {
  const status = periodStatus(period)
  const action = status === 'closed' ? 'reopen' : 'close'
  const [open, setOpen] = useState(false)
  const [checklist, setChecklist] = useState(null)
  const [reason, setReason] = useState('')
  const [working, setWorking] = useState(false)
  const [requestKey, setRequestKey] = useState('')

  const start = async () => {
    setOpen(true)
    setChecklist(null)
    setReason('')
    setRequestKey(window.crypto.randomUUID())
    try {
      setChecklist((await accountingPeriodCloseChecklist(period.id, action)).checklist)
    } catch (error) {
      onError(error.message)
      setOpen(false)
    }
  }

  const submit = async event => {
    event.preventDefault()
    setWorking(true)
    try {
      await createAccountingPeriodCloseRequest(period.id, { action, reason: reason.trim() || null, request_key: requestKey })
      setOpen(false)
      onDone(action === 'close'
        ? 'قُدّم طلب الإقفال. الفترة الآن قيد مراجعة الإقفال ولا تستقبل قيودًا حتى البت في الطلب.'
        : 'قُدّم طلب إعادة الفتح وينتظر الاعتماد.')
    } catch (error) {
      if (error.payload?.checklist) setChecklist(error.payload.checklist)
      onError(error.message)
    } finally {
      setWorking(false)
    }
  }

  const canStart = canRequest && !hasPendingRequest && status !== 'closing_review'

  return (
    <div className="system-stack">
      <div className="flex flex-wrap items-center gap-2">
        <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold">{PERIOD_STATUS_LABELS[status] || status}</span>
        {canStart && !open && (
          <button className="system-button" type="button" disabled={busy} onClick={start}>
            {action === 'close' ? 'طلب إقفال الفترة' : 'طلب إعادة فتح الفترة'}
          </button>
        )}
      </div>
      {open && (
        <form className="system-preview system-stack" onSubmit={submit}>
          <h5 className="font-bold">فحص {ACTION_LABELS[action]} الفترة «{period.name}»</h5>
          {checklist ? <ChecklistView checklist={checklist} /> : <p role="status">جارٍ فحص الفترة…</p>}
          <label className="system-label">
            {action === 'reopen' ? 'سبب إعادة الفتح (إلزامي)' : 'ملاحظة (اختيارية)'}
            <textarea
              className="system-input"
              rows={2}
              required={action === 'reopen'}
              minLength={action === 'reopen' ? 5 : undefined}
              maxLength={2000}
              value={reason}
              onChange={event => setReason(event.target.value)}
            />
          </label>
          <p className="text-sm">يُعتمد الطلب من مستخدم آخر مخوّل، إلا إذا مُنحت صلاحية الاعتماد الذاتي صراحة.</p>
          <div className="system-actions">
            <button className="system-button system-button-primary" type="submit" disabled={working || !checklist?.can_proceed}>
              تقديم طلب {ACTION_LABELS[action]}
            </button>
            <button className="system-button" type="button" disabled={working} onClick={() => setOpen(false)}>إلغاء</button>
          </div>
        </form>
      )}
    </div>
  )
}

/** Pending requests with approve / reject / withdraw actions. */
export function PeriodCloseRequestsPanel({ currentUserId, refreshKey, onChanged, onError, onPermissions }) {
  const [state, setState] = useState({ requests: [], permissions: null, loaded: false })
  const [decision, setDecision] = useState({})
  const [working, setWorking] = useState(false)
  // Latest page callbacks without making them effect dependencies (reload only on refreshKey).
  const callbacks = useRef({ onPermissions, onError })
  useEffect(() => {
    callbacks.current = { onPermissions, onError }
  })

  useEffect(() => {
    let active = true
    accountingPeriodCloseRequests('pending')
      .then(result => {
        if (!active) return
        setState({ requests: result.requests, permissions: result.permissions, loaded: true })
        callbacks.current.onPermissions?.(result.permissions, result.requests)
      })
      .catch(error => { if (active) callbacks.current.onError(error.message) })
    return () => { active = false }
  }, [refreshKey])

  const act = async (closeRequest, kind) => {
    setWorking(true)
    try {
      const text = (decision[closeRequest.id] || '').trim()
      if (kind === 'approve') await approveAccountingPeriodCloseRequest(closeRequest.id, { note: text || null })
      if (kind === 'reject') await rejectAccountingPeriodCloseRequest(closeRequest.id, { reason: text })
      if (kind === 'cancel') await cancelAccountingPeriodCloseRequest(closeRequest.id)
      setDecision(previous => ({ ...previous, [closeRequest.id]: '' }))
      onChanged({
        approve: closeRequest.action === 'close' ? 'اعتُمد الطلب وأُقفلت الفترة.' : 'اعتُمد الطلب وأُعيد فتح الفترة.',
        reject: 'رُفض الطلب.',
        cancel: 'سُحب الطلب.',
      }[kind])
    } catch (error) {
      onError(error.message)
    } finally {
      setWorking(false)
    }
  }

  if (!state.loaded || state.requests.length === 0) return null
  const { permissions } = state

  return (
    <section className="system-panel system-stack">
      <h2 className="text-lg font-bold">طلبات إقفال وإعادة فتح الفترات المعلقة ({state.requests.length})</h2>
      {state.requests.map(closeRequest => {
        const mine = closeRequest.requested_by?.id === currentUserId
        const canApprove = permissions?.can_approve && (!mine || permissions?.can_self_approve)
        return (
          <article className="system-preview system-stack" key={closeRequest.id}>
            <p className="font-bold">
              {ACTION_LABELS[closeRequest.action]} الفترة «{closeRequest.period?.name}»{' '}
              <span dir="ltr">({closeRequest.period?.starts_on} — {closeRequest.period?.ends_on})</span>
            </p>
            <p className="text-sm">مقدّم الطلب: {closeRequest.requested_by?.name || '—'}{closeRequest.reason ? ` · السبب: ${closeRequest.reason}` : ''}</p>
            <details>
              <summary className="cursor-pointer text-sm">نتيجة الفحص عند تقديم الطلب</summary>
              <ChecklistView checklist={closeRequest.checklist} />
            </details>
            {mine && permissions?.can_approve && !permissions?.can_self_approve && (
              <p className="text-sm">قدّمت هذا الطلب بنفسك؛ يلزم اعتماده من مستخدم آخر.</p>
            )}
            {(canApprove || permissions?.can_approve) && (
              <label className="system-label">ملاحظة الاعتماد أو سبب الرفض
                <textarea
                  className="system-input"
                  rows={2}
                  maxLength={2000}
                  value={decision[closeRequest.id] || ''}
                  onChange={event => setDecision(previous => ({ ...previous, [closeRequest.id]: event.target.value }))}
                />
              </label>
            )}
            <div className="system-actions">
              {canApprove && (
                <button className="system-button system-button-primary" type="button" disabled={working} onClick={() => act(closeRequest, 'approve')}>
                  {mine ? 'اعتماد ذاتي' : 'اعتماد'}
                </button>
              )}
              {permissions?.can_approve && (
                <button
                  className="system-button"
                  type="button"
                  disabled={working || (decision[closeRequest.id] || '').trim().length < 5}
                  onClick={() => act(closeRequest, 'reject')}
                >
                  رفض
                </button>
              )}
              {mine && permissions?.can_request && (
                <button className="system-button" type="button" disabled={working} onClick={() => act(closeRequest, 'cancel')}>سحب الطلب</button>
              )}
            </div>
          </article>
        )
      })}
    </section>
  )
}
