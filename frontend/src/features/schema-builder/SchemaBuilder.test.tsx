import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'
import { describe, expect, it } from 'vitest'
import { I18nProvider } from '@/i18n'
import { emptyField } from '@/types/field'
import { SchemaBuilder } from './SchemaBuilder'
import type { SchemaField } from '@/types/field'

function Harness() {
  const [schema, setSchema] = useState<SchemaField[]>([])
  return <SchemaBuilder schema={schema} onChange={setSchema} />
}

function wrap(ui: React.ReactNode) {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  })
  return (
    <QueryClientProvider client={client}>
      <I18nProvider initialLocale="en">{ui}</I18nProvider>
    </QueryClientProvider>
  )
}

describe('SchemaBuilder', () => {
  it('keeps target errors on the submitted row until corrected, even when collapsed', async () => {
    const user = userEvent.setup()
    const author = { ...emptyField('relation'), name: 'author', config: { relatedSlug: 'authorz' } }
    const other = { ...emptyField('relation'), name: 'editor', config: { relatedSlug: 'editorz' } }
    const validation = {
      submitted: [author, other],
      errors: { 'fields.0.config.relatedSlug': ['Unknown resource authorz'] },
    }
    function Editor() {
      const [schema, setSchema] = useState([other, author] as SchemaField[])
      return <SchemaBuilder schema={schema} onChange={setSchema} validation={validation} />
    }
    render(wrap(<Editor />))
    const message = screen.getByText('Unknown resource authorz')
    const row = message.closest('li')!
    expect(row).toHaveTextContent('author')
    await user.click(row.querySelectorAll('button')[1]!)
    const input = screen.getByDisplayValue('authorz')
    expect(input).toHaveAttribute('aria-invalid', 'true')
    await user.clear(input)
    expect(input).not.toHaveAttribute('aria-invalid')
    expect(screen.queryByText('Unknown resource authorz')).not.toBeInTheDocument()
  })

  it.each(['hero.0', 'hero.fields.0'])(
    'shows and clears nested target errors for %s',
    async (path) => {
      const user = userEvent.setup()
      const fields = [
        { name: 'writer', type: 'relation', config: { relatedSlug: 'authorz' } },
        { name: 'editor', type: 'relation', config: { relatedSlug: 'authors' } },
      ]
      const hero = path.includes('fields') ? { fields } : fields
      const block = { ...emptyField('blocks'), name: 'body', config: { components: { hero } } }
      const validation = {
        submitted: [block],
        errors: {
          [`fields.0.config.components.${path}.config.relatedSlug`]: ['Unknown resource authorz'],
        },
      }
      function Editor() {
        const [schema, setSchema] = useState<SchemaField[]>([block])
        return <SchemaBuilder schema={schema} onChange={setSchema} validation={validation} />
      }
      render(wrap(<Editor />))
      const row = screen.getByText('Unknown resource authorz').closest('li')!
      await user.click(row.querySelectorAll('button')[1]!)
      await user.click(screen.getAllByRole('button', { name: 'Move nested field down' })[0]!)
      expect(screen.getByDisplayValue('authors')).not.toHaveAttribute('aria-invalid')
      const input = screen.getByDisplayValue('authorz')
      expect(input).toHaveAttribute('aria-invalid', 'true')
      expect(screen.getByText('Unknown resource authorz')).toBeInTheDocument()
      await user.clear(input)
      expect(input).not.toHaveAttribute('aria-invalid')
      expect(screen.queryByText('Unknown resource authorz')).not.toBeInTheDocument()
    },
  )

  it('adds a field', async () => {
    const user = userEvent.setup()
    render(wrap(<Harness />))
    await user.click(screen.getByRole('button', { name: /Add field/i }))
    expect(screen.getByText('Untitled')).toBeInTheDocument()
  })

  it('keeps focus while typing the field name', async () => {
    const user = userEvent.setup()
    render(wrap(<Harness />))
    await user.click(screen.getByRole('button', { name: /Add field/i }))

    const nameInput = screen.getByPlaceholderText('title')
    await user.click(nameInput)
    await user.keyboard('hello')

    expect(nameInput).toHaveFocus()
    expect(nameInput).toHaveValue('hello')
  })
})
