import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { FieldError } from '@/components/FieldError'
import { LanguageSelect } from '@/components/LanguageSelect'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Form } from '@/components/ui/form'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { useI18n, type Locale } from '@/i18n'
import { ApiError, clearToken, installApi } from '@/lib/api'
import { normalizeFieldErrors, type FieldErrors } from '@/lib/formErrors'
import styles from './InstallPage.module.css'
import type { InstallStatus } from '@/types/system'

const stepKeys = [
  'install.step.files',
  'install.step.database',
  'install.step.application',
  'install.step.administrator',
] as const

const platforms = [
  ['debian', 'Debian/Ubuntu'],
  ['rhel', 'RHEL/Fedora'],
  ['alpine', 'Alpine'],
  ['macos', 'macOS'],
] as const

function Requirements({ report }: { report: InstallStatus['requirements'] }) {
  const { t } = useI18n()
  return (
    <ul className={styles.checks}>
      {report.details
        ? Object.values(report.details).map((row) => (
            <li key={row.id}>
              <div
                className={
                  row.ok
                    ? styles.checkOk
                    : row.severity === 'optional'
                      ? styles.warning
                      : styles.checkFail
                }
              >
                <strong>{row.label}</strong> ·{' '}
                {row.severity === 'optional' ? t('common.optional') : t('common.required')} —{' '}
                {row.actual}
              </div>
              {!row.ok && (
                <>
                  {row.impact && <p>{row.impact}</p>}
                  <p>{row.remediation.hosting}</p>
                  <details>
                    <summary>{t('install.commands')}</summary>
                    {platforms.map(([platform, label]) => (
                      <div key={platform}>
                        {label} <code>{row.remediation[platform]}</code>
                      </div>
                    ))}
                    <a href={row.docs} target="_blank" rel="noopener noreferrer">
                      {t('nav.documentation')}
                    </a>
                  </details>
                </>
              )}
            </li>
          ))
        : Object.entries(report.checks).map(([key, ok]) => (
            <li key={key} className={ok ? styles.checkOk : styles.checkFail}>
              {key}: {ok ? t('install.ok') : t('install.fail')}
            </li>
          ))}
    </ul>
  )
}

export function InstallPage() {
  const { t, locale, setLocale } = useI18n()
  const [step, setStep] = useState(0)
  const [busy, setBusy] = useState(false)
  const {
    data: status,
    error,
    isFetching,
    refetch,
  } = useQuery({
    queryKey: ['install', 'status'],
    queryFn: () => installApi<InstallStatus>('status'),
    enabled: step === 0,
    networkMode: 'always',
    retry: false,
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
  })
  const canContinue = status?.requirements.ok && !isFetching && !error && !busy
  const [message, setMessage] = useState<string | null>(null)
  const [done, setDone] = useState(false)
  const [adminUrl, setAdminUrl] = useState('/admin')
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})
  const [db, setDb] = useState({
    host: '127.0.0.1',
    port: 3306,
    name: 'hcms',
    user: 'root',
    password: '',
    charset: 'utf8mb4',
  })
  const [app, setApp] = useState({
    name: 'HCMS',
    url: window.location.origin,
    timezone: 'UTC',
    publicDir: 'public',
    adminBase: 'admin',
  })
  const [admin, setAdmin] = useState({
    name: '',
    email: '',
    password: '',
    passwordConfirm: '',
  })

  function onLanguageChange(next: Locale) {
    setLocale(next)
  }

  function clearError(key: string) {
    setFieldErrors((prev) => {
      if (!prev[key]) return prev
      const next = { ...prev }
      delete next[key]
      return next
    })
  }

  function showValidationError(err: ApiError, source: 'database' | 'complete') {
    const fields = normalizeFieldErrors(err.fields)
    // The installer returns flat keys. On complete, name and password belong
    // to the administrator, even though earlier forms have those keys too.
    const fieldStep = (key: string) => {
      if (source === 'database') return Object.hasOwn(db, key) ? 1 : null
      if (Object.hasOwn(admin, key)) return 3
      if (Object.hasOwn(app, key)) return 2
      return Object.hasOwn(db, key) ? 1 : null
    }
    const entries = Object.entries(fields)
    const target = entries.map(([key]) => fieldStep(key)).find((value) => value !== null)
    const visible: FieldErrors = {}
    const hidden: string[] = []
    for (const [key, messages] of entries) {
      if (fieldStep(key) === target) visible[key] = messages
      else hidden.push(...messages)
    }
    if (target !== undefined) setStep(target)
    setFieldErrors(visible)
    setMessage(hidden.join(' ') || (target === undefined ? err.message : null))
  }

  function validateDatabase(): boolean {
    const errors: FieldErrors = {}
    if (!db.host.trim()) errors.host = [t('install.validation.hostRequired')]
    if (!Number.isFinite(db.port) || db.port < 1 || db.port > 65535) {
      errors.port = [t('install.validation.portInvalid')]
    }
    if (!db.name.trim()) errors.name = [t('install.validation.dbNameRequired')]
    if (!db.user.trim()) errors.user = [t('install.validation.userRequired')]
    setFieldErrors(errors)
    return Object.keys(errors).length === 0
  }

  function validateApplication(): boolean {
    const errors: FieldErrors = {}
    if (!app.name.trim()) errors.name = [t('install.validation.appNameRequired')]
    const url = app.url.trim()
    if (!url) {
      errors.url = [t('install.validation.urlRequired')]
    } else {
      try {
        const parsed = new URL(url)
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
          errors.url = [t('install.validation.urlInvalid')]
        }
      } catch {
        errors.url = [t('install.validation.urlInvalid')]
      }
    }
    if (!app.timezone.trim()) errors.timezone = [t('install.validation.timezoneRequired')]
    if (!app.publicDir.trim()) errors.publicDir = [t('install.validation.publicDirRequired')]
    setFieldErrors(errors)
    return Object.keys(errors).length === 0
  }

  function validateAdministrator(): boolean {
    const errors: FieldErrors = {}
    if (!admin.name.trim()) errors.name = [t('install.validation.nameRequired')]
    if (!admin.email.trim()) {
      errors.email = [t('install.validation.emailRequired')]
    } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(admin.email.trim())) {
      errors.email = [t('install.validation.emailInvalid')]
    }
    if (!admin.password) {
      errors.password = [t('install.validation.passwordRequired')]
    } else if (admin.password.length < 8) {
      errors.password = [t('install.validation.passwordMin')]
    }
    if (!admin.passwordConfirm) {
      errors.passwordConfirm = [t('install.validation.passwordConfirmRequired')]
    } else if (admin.password !== admin.passwordConfirm) {
      errors.passwordConfirm = [t('install.validation.passwordMismatch')]
    }
    setFieldErrors(errors)
    return Object.keys(errors).length === 0
  }

  async function download() {
    if (!canContinue || !status) return
    if (status.suggestedPublicDir) {
      setApp((prev) => ({ ...prev, publicDir: status.suggestedPublicDir ?? prev.publicDir }))
    }
    if (status.srcReady) {
      setMessage(t('install.filesPresent'))
      setStep(1)
      return
    }
    setBusy(true)
    setMessage(t('install.downloading'))
    try {
      const result = await installApi<{ skipped?: boolean; version?: string }>('download')
      setMessage(
        result.skipped
          ? t('install.filesPresentShort')
          : t('install.downloaded', { version: result.version ?? '' }),
      )
      setStep(1)
    } catch (err) {
      setMessage(err instanceof Error ? err.message : t('install.downloadFailed'))
    } finally {
      setBusy(false)
    }
  }

  async function testConnection(advance = false) {
    if (busy) return
    setMessage(null)
    if (!validateDatabase()) return
    setBusy(true)
    try {
      const result = await installApi<{ ok: boolean; error?: string }>('test-connection', {
        database: db,
      })
      if (!result.ok) {
        setMessage(result.error ?? t('install.connectionFailed'))
      } else if (advance) {
        setStep(2)
      } else {
        setMessage(t('install.connectionOk'))
      }
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fields).length > 0) {
        showValidationError(err, 'database')
      } else {
        setMessage(err instanceof Error ? err.message : t('install.connectionFailed'))
      }
    } finally {
      setBusy(false)
    }
  }

  async function complete() {
    if (!validateAdministrator()) {
      setMessage(null)
      return
    }
    setMessage(t('install.installing'))
    try {
      const result = await installApi<{ ok?: boolean; adminUrl?: string }>('complete', {
        database: db,
        application: { ...app, language: locale },
        administrator: admin,
      })
      // Previous install's admin token is dead — don't carry it into the panel.
      clearToken()
      if (typeof result.adminUrl === 'string' && result.adminUrl !== '') {
        setAdminUrl(result.adminUrl)
      }
      setDone(true)
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.fields).length > 0) {
        showValidationError(err, 'complete')
        return
      }
      setMessage(err instanceof Error ? err.message : t('install.failed'))
    }
  }

  if (done) {
    return (
      <div className={styles.page}>
        <Card>
          <CardHeader>
            <CardTitle>{t('install.completedTitle')}</CardTitle>
            <CardDescription>{t('install.completedDescription')}</CardDescription>
          </CardHeader>
          <CardContent>
            <Button
              onClick={() => {
                window.location.href = adminUrl
              }}
            >
              {t('install.openAdmin')}
            </Button>
          </CardContent>
        </Card>
      </div>
    )
  }

  const dbFields = [
    ['host', 'install.host'],
    ['port', 'install.port'],
    ['name', 'install.database'],
    ['user', 'install.user'],
    ['password', 'common.password'],
    ['charset', 'install.charset'],
  ] as const

  return (
    <div className={styles.page}>
      <Card>
        <CardHeader className={styles.header}>
          <div className={styles.headerRow}>
            <div className={styles.intro}>
              <CardTitle>{t('install.title')}</CardTitle>
              <CardDescription>
                {t('install.stepOf', {
                  current: step + 1,
                  total: stepKeys.length,
                  name: t(stepKeys[step] ?? stepKeys[0]),
                })}
              </CardDescription>
            </div>
            <div className={styles.langBlock}>
              <Label htmlFor="install-lang" className={styles.langLabel}>
                {t('common.language')}
              </Label>
              <LanguageSelect id="install-lang" value={locale} onChange={onLanguageChange} />
            </div>
          </div>
        </CardHeader>
        <CardContent className={styles.content}>
          {step === 0 ? (
            <>
              {isFetching ? (
                <p className={styles.muted}>{t('install.checking')}</p>
              ) : error ? (
                <p role="alert" className={styles.checkFail}>
                  {error.message}
                </p>
              ) : status ? (
                <Requirements report={status.requirements} />
              ) : null}
              <div className={styles.actions}>
                <Button
                  variant="outline"
                  disabled={isFetching || busy}
                  onClick={() => {
                    setMessage(null)
                    void refetch()
                  }}
                >
                  {t('install.checkAgain')}
                </Button>
                <Button disabled={!canContinue} onClick={() => void download()}>
                  {status?.srcReady ? t('common.continue') : t('install.downloadContinue')}
                </Button>
              </div>
            </>
          ) : null}

          {step === 1 ? (
            <Form className={styles.content} onSubmit={() => void testConnection(true)}>
              {dbFields.map(([key, labelKey]) => (
                <div key={key} className={styles.field}>
                  <Label>{t(labelKey)}</Label>
                  <Input
                    type={key === 'password' ? 'password' : 'text'}
                    disabled={busy}
                    value={String(db[key])}
                    aria-invalid={Boolean(fieldErrors[key]?.length)}
                    onChange={(e) => {
                      clearError(key)
                      setDb((prev) => ({
                        ...prev,
                        [key]: key === 'port' ? Number(e.target.value) : e.target.value,
                      }))
                    }}
                  />
                  <FieldError messages={fieldErrors[key]} />
                </div>
              ))}
              <div className={styles.actions}>
                <Button
                  type="button"
                  variant="outline"
                  disabled={busy}
                  onClick={() => void testConnection()}
                >
                  {t('install.testConnection')}
                </Button>
                <Button type="submit" disabled={busy}>
                  {t('common.continue')}
                </Button>
              </div>
            </Form>
          ) : null}

          {step === 2 ? (
            <Form
              className={styles.content}
              onSubmit={() => {
                if (!validateApplication()) return
                setFieldErrors({})
                setMessage(null)
                setStep(3)
              }}
            >
              <div className={styles.field}>
                <Label>{t('install.appName')}</Label>
                <Input
                  value={app.name}
                  aria-invalid={Boolean(fieldErrors.name?.length)}
                  onChange={(e) => {
                    clearError('name')
                    setApp({ ...app, name: e.target.value })
                  }}
                />
                <FieldError messages={fieldErrors.name} />
              </div>
              <div className={styles.field}>
                <Label>{t('install.url')}</Label>
                <Input
                  value={app.url}
                  aria-invalid={Boolean(fieldErrors.url?.length)}
                  onChange={(e) => {
                    clearError('url')
                    setApp({ ...app, url: e.target.value })
                  }}
                />
                <FieldError messages={fieldErrors.url} />
              </div>
              <div className={styles.field}>
                <Label>{t('install.timezone')}</Label>
                <Input
                  value={app.timezone}
                  aria-invalid={Boolean(fieldErrors.timezone?.length)}
                  onChange={(e) => {
                    clearError('timezone')
                    setApp({ ...app, timezone: e.target.value })
                  }}
                />
                <FieldError messages={fieldErrors.timezone} />
              </div>
              <div className={styles.field}>
                <Label htmlFor="app-language">{t('common.language')}</Label>
                <LanguageSelect id="app-language" value={locale} onChange={onLanguageChange} />
              </div>
              <div className={styles.field}>
                <Label>{t('install.publicDir')}</Label>
                <Input
                  value={app.publicDir}
                  aria-invalid={Boolean(fieldErrors.publicDir?.length)}
                  onChange={(e) => {
                    clearError('publicDir')
                    setApp({ ...app, publicDir: e.target.value })
                  }}
                  placeholder="public"
                  list="public-dir-suggestions"
                />
                <datalist id="public-dir-suggestions">
                  <option value="public" />
                  <option value="public_html" />
                  <option value="www" />
                  <option value="htdocs" />
                </datalist>
                <FieldError messages={fieldErrors.publicDir} />
                <p className={styles.hint}>
                  {status?.insideWebRoot
                    ? t('install.publicDirHintInside', { folder: app.publicDir })
                    : t('install.publicDirHint', {
                        admin: app.adminBase ? `/${app.adminBase}` : '/',
                        nested: `/${app.publicDir}/admin`,
                      })}
                </p>
              </div>
              <div className={styles.field}>
                <Label>{t('install.adminBase')}</Label>
                <Input
                  value={app.adminBase}
                  aria-invalid={Boolean(fieldErrors.adminBase?.length)}
                  onChange={(e) => {
                    clearError('adminBase')
                    setApp({ ...app, adminBase: e.target.value.trim().replace(/^\/+/, '') })
                  }}
                  placeholder="admin"
                />
                <FieldError messages={fieldErrors.adminBase} />
                <p className={styles.hint}>{t('install.adminBaseHint')}</p>
              </div>
              <Button type="submit">{t('common.continue')}</Button>
            </Form>
          ) : null}

          {step === 3 ? (
            <Form className={styles.content} onSubmit={() => void complete()}>
              <div className={styles.field}>
                <Label>{t('install.adminName')}</Label>
                <Input
                  value={admin.name}
                  aria-invalid={Boolean(fieldErrors.name?.length)}
                  onChange={(e) => {
                    clearError('name')
                    setAdmin({ ...admin, name: e.target.value })
                  }}
                />
                <FieldError messages={fieldErrors.name} />
              </div>
              <div className={styles.field}>
                <Label>{t('common.email')}</Label>
                <Input
                  type="email"
                  value={admin.email}
                  aria-invalid={Boolean(fieldErrors.email?.length)}
                  onChange={(e) => {
                    clearError('email')
                    setAdmin({ ...admin, email: e.target.value })
                  }}
                />
                <FieldError messages={fieldErrors.email} />
              </div>
              <div className={styles.field}>
                <Label>{t('common.password')}</Label>
                <Input
                  type="password"
                  value={admin.password}
                  aria-invalid={Boolean(fieldErrors.password?.length)}
                  onChange={(e) => {
                    clearError('password')
                    setAdmin({ ...admin, password: e.target.value })
                  }}
                />
                <FieldError messages={fieldErrors.password} />
              </div>
              <div className={styles.field}>
                <Label>{t('common.confirm')}</Label>
                <Input
                  type="password"
                  value={admin.passwordConfirm}
                  aria-invalid={Boolean(fieldErrors.passwordConfirm?.length)}
                  onChange={(e) => {
                    clearError('passwordConfirm')
                    setAdmin({ ...admin, passwordConfirm: e.target.value })
                  }}
                />
                <FieldError messages={fieldErrors.passwordConfirm} />
              </div>
              <Button type="submit">{t('install.install')}</Button>
            </Form>
          ) : null}

          {message ? (
            <p role="status" className={styles.muted}>
              {message}
            </p>
          ) : null}
        </CardContent>
      </Card>
    </div>
  )
}
