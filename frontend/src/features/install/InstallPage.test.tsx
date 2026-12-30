import { fireEvent, screen } from '@testing-library/react'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/render'
import { InstallPage } from './InstallPage'

const ready = {
  installed: false,
  srcReady: true,
  version: '0.1.0',
  suggestedPublicDir: 'public_html',
  requirements: { ok: true, phpVersion: '8.3.0', checks: { php: true, writable: true } },
}

const failure = {
  id: 'writable',
  label: 'Writable directories',
  severity: 'required',
  ok: false,
  actual: 'Cannot write: /site/storage',
  impact: '',
  remediation: { hosting: 'Grant PHP access', debian: 'chmod u+wx -- DIR' },
  docs: 'https://github.com/lnked/hcms/blob/main/docs/installation.md#requirements',
}

const blocked = {
  ...ready,
  requirements: { ...ready.requirements, ok: false, checks: { writable: false } },
}

function setup(...responses: Response[]) {
  const request = vi.fn<typeof fetch>()
  for (const response of responses) request.mockResolvedValueOnce(response)
  vi.stubGlobal('fetch', request)
  renderWithProviders(
    <StrictMode>
      <InstallPage />
    </StrictMode>,
  )
  return request
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('InstallPage', () => {
  it('blocks a ready source tree until required checks pass, then skips the download', async () => {
    const request = setup(
      Response.json({
        ...blocked,
        requirements: { ...blocked.requirements, details: { writable: failure } },
      }),
      Response.json(ready),
    )
    expect(await screen.findByText('Grant PHP access')).toBeInTheDocument()
    expect(screen.getByText(/Cannot write: \/site\/storage/)).toBeInTheDocument()
    expect(screen.getByText('chmod u+wx -- DIR')).toBeInTheDocument()
    expect(screen.getByText('Documentation')).toHaveAttribute('href', failure.docs)
    expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled()
    expect(request).toHaveBeenCalledTimes(1)
    expect(request).toHaveBeenCalledWith(
      '/install.php?action=status',
      expect.objectContaining({ method: 'GET' }),
    )
    fireEvent.click(screen.getByRole('button', { name: 'Check again' }))
    await screen.findByText(/writable.*OK/i)
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    expect(await screen.findByText(/Step 2 \/ 4: Database/)).toBeInTheDocument()
    expect(request).toHaveBeenCalledTimes(2)
  })

  it('shows optional warnings and allows continuing without downloading', async () => {
    const gd = {
      ...failure,
      id: 'gd',
      label: 'GD',
      severity: 'optional',
      actual: 'Unavailable',
      impact: 'Image resizing disabled',
    }
    const request = setup(
      Response.json({ ...ready, requirements: { ...ready.requirements, details: { gd } } }),
    )
    expect(await screen.findByText('Image resizing disabled')).toBeInTheDocument()
    expect(screen.getByText(/Optional/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    expect(await screen.findByText(/Step 2 \/ 4: Database/)).toBeInTheDocument()
    expect(request).toHaveBeenCalledTimes(1)
  })

  it('retries a failed status request and blocks legacy failures without details', async () => {
    const request = setup(
      Response.json({ error: { message: 'Status unavailable' } }, { status: 503 }),
      Response.json(blocked),
    )
    expect(await screen.findByText('Status unavailable')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Check again' }))
    expect(await screen.findByText(/writable.*fail/i)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled()
    expect(request).toHaveBeenCalledTimes(2)
  })

  it('downloads missing files only after a successful check', async () => {
    const request = setup(
      Response.json({ ...ready, srcReady: false }),
      Response.json({ version: '1.0' }),
    )
    await screen.findByText(/writable.*OK/i)
    fireEvent.click(screen.getByRole('button', { name: /Download latest/ }))
    expect(await screen.findByText(/Step 2 \/ 4: Database/)).toBeInTheDocument()
    expect(request).toHaveBeenLastCalledWith(
      '/install.php?action=download',
      expect.objectContaining({ method: 'POST' }),
    )
  })

  it('keeps database failures on the form and advances only after a successful test', async () => {
    const request = setup(
      Response.json(ready),
      Response.json({ ok: false, error: 'Database connection failed: denied' }, { status: 400 }),
      Response.json(
        { error: { code: 'VALIDATION_ERROR', fields: { host: ['Check host'] } } },
        { status: 422 },
      ),
      Response.json({ ok: true }),
    )
    fireEvent.click(await screen.findByRole('button', { name: 'Continue' }))
    fireEvent.click(screen.getByRole('button', { name: 'Test connection' }))
    expect(await screen.findByText('Database connection failed: denied')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    expect(await screen.findByText('Check host')).toBeInTheDocument()
    expect(screen.getByDisplayValue('127.0.0.1')).toHaveAttribute('aria-invalid', 'true')
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    expect(await screen.findByText(/Step 3 \/ 4: Application/)).toBeInTheDocument()
    expect(screen.getByDisplayValue('public_html')).toBeInTheDocument()
    expect(request).toHaveBeenLastCalledWith(
      '/install.php?action=test-connection',
      expect.objectContaining({ method: 'POST', body: expect.stringContaining('"database"') }),
    )
  })
})
