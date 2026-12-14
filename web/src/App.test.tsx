import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { App } from './App'
import { PAGE_LIMIT, SYNC_CLIENT_REV } from './api'

const SESSION = '11111111-1111-1111-1111-111111111111'

type FetchCall = {
    url: string
    method: string
    body: BodyInit | null | undefined
}

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    })
}

function page(rows: Array<{ line: number; action: string; reason: string }>, nextAfter: number | null) {
    return jsonResponse({
        session_id: SESSION,
        rows,
        next_after: nextAfter,
    })
}

function installFetch(handler: (call: FetchCall) => Response | Promise<Response>): FetchCall[] {
    const calls: FetchCall[] = []
    vi.stubGlobal('fetch', (input: RequestInfo | URL, init?: RequestInit) => {
        const call = {
            url: String(input),
            method: init?.method ?? 'GET',
            body: init?.body,
        }
        calls.push(call)
        return Promise.resolve(handler(call))
    })

    return calls
}

async function upload(user: ReturnType<typeof userEvent.setup>): Promise<void> {
    const file = new File(['email,first_name\n'], 'enrolments.csv', { type: 'text/csv' })
    await user.upload(screen.getByLabelText('Enrolment CSV'), file)
    await user.click(screen.getByRole('button', { name: 'Upload and preview' }))
}

describe('enrolment sync ui', () => {
    it('uploads a csv and shows the preview page', async () => {
        const calls = installFetch((call) => {
            if (call.method === 'POST' && call.url === '/imports') {
                return jsonResponse({ session_id: SESSION }, 201)
            }

            if (call.url === `/imports/${SESSION}/rows?after=0&limit=${PAGE_LIMIT}`) {
                return page([{ line: 1, action: 'create', reason: 'ok' }], null)
            }

            throw new Error(`unexpected ${call.method} ${call.url}`)
        })
        const user = userEvent.setup()
        render(<App />)

        expect(screen.getByRole('button', { name: 'Upload and preview' })).toBeEnabled()
        const file = new File(['email,first_name\n'], 'enrolments.csv', { type: 'text/csv' })
        expect(screen.getByText('No file selected.')).toBeInTheDocument()
        await user.upload(screen.getByLabelText('Enrolment CSV'), file)
        expect(screen.getByText('enrolments.csv')).toBeInTheDocument()
        await user.click(screen.getByRole('button', { name: 'Upload and preview' }))

        expect(await screen.findByRole('cell', { name: 'Create' })).toBeInTheDocument()
        expect(screen.getByRole('cell', { name: 'OK' })).toBeInTheDocument()
        expect(screen.getByRole('status')).toHaveTextContent('Preview ready.')
        expect(screen.getByRole('listitem', { current: 'step' })).toHaveTextContent('Preview')
        const uploaded = calls[0]?.body
        expect(uploaded).toBeInstanceOf(FormData)
        const uploadedFile = uploaded instanceof FormData ? uploaded.get('file') : null
        expect(uploadedFile).toBeInstanceOf(File)
        expect(uploadedFile instanceof File ? uploadedFile.name : '').toBe('enrolments.csv')
        expect(SYNC_CLIENT_REV).toBe('6279b67c')
    })

    it('shows an upload error and does not render a preview', async () => {
        installFetch(() => jsonResponse({ error: 'CSV is missing required columns: email' }, 400))
        const user = userEvent.setup()
        render(<App />)
        await upload(user)

        expect(await screen.findByRole('alert')).toHaveTextContent('CSV is missing required columns: email')
        expect(screen.queryByRole('table')).not.toBeInTheDocument()
    })

    it('filters and pages one request at a time', async () => {
        const calls = installFetch((call) => {
            if (call.method === 'POST' && call.url === '/imports') {
                return jsonResponse({ session_id: SESSION }, 201)
            }

            if (call.url === `/imports/${SESSION}/rows?after=0&limit=${PAGE_LIMIT}`) {
                return page([{ line: 1, action: 'create', reason: 'ok' }], 1)
            }

            if (call.url === `/imports/${SESSION}/rows?after=1&limit=${PAGE_LIMIT}`) {
                return page([{ line: 2, action: 'update', reason: 'ok' }], null)
            }

            if (
                call.url ===
                `/imports/${SESSION}/rows?after=0&limit=${PAGE_LIMIT}&action=skip&reason=invalid_email`
            ) {
                return page([], null)
            }

            throw new Error(`unexpected ${call.method} ${call.url}`)
        })
        const user = userEvent.setup()
        render(<App />)
        await upload(user)

        expect(await screen.findByRole('cell', { name: '1' })).toBeInTheDocument()
        await user.click(screen.getByRole('button', { name: 'Next page' }))

        expect(await screen.findByRole('cell', { name: 'Update' })).toBeInTheDocument()
        expect(screen.queryByRole('cell', { name: 'Create' })).not.toBeInTheDocument()
        await user.click(screen.getByRole('button', { name: 'Previous page' }))
        expect(await screen.findByRole('cell', { name: 'Create' })).toBeInTheDocument()

        await user.selectOptions(screen.getByLabelText('Action'), 'skip')
        await user.selectOptions(screen.getByLabelText('Reason'), 'invalid_email')
        await user.click(screen.getByRole('button', { name: 'Show rows' }))

        expect(await screen.findByText('No rows match these filters.')).toBeInTheDocument()
        expect(screen.queryByRole('cell', { name: 'Create' })).not.toBeInTheDocument()
        const rowUrls = calls.filter((call) => call.url.includes('/rows?')).map((call) => call.url)
        expect(rowUrls).toEqual([
            `/imports/${SESSION}/rows?after=0&limit=${PAGE_LIMIT}`,
            `/imports/${SESSION}/rows?after=1&limit=${PAGE_LIMIT}`,
            `/imports/${SESSION}/rows?after=0&limit=${PAGE_LIMIT}`,
            `/imports/${SESSION}/rows?after=0&limit=${PAGE_LIMIT}&action=skip&reason=invalid_email`,
        ])
    })

    it('applies the session and shows the result page', async () => {
        installFetch((call) => {
            if (call.method === 'POST' && call.url === '/imports') {
                return jsonResponse({ session_id: SESSION }, 201)
            }

            if (call.url === `/imports/${SESSION}/rows?after=0&limit=${PAGE_LIMIT}`) {
                return page([{ line: 1, action: 'create', reason: 'ok' }], null)
            }

            if (call.method === 'POST' && call.url === `/imports/${SESSION}/apply`) {
                return jsonResponse({ session_id: SESSION })
            }

            if (call.url === `/imports/${SESSION}/result?after=0&limit=${PAGE_LIMIT}`) {
                return page([{ line: 1, action: 'skip', reason: 'stale_source' }], null)
            }

            throw new Error(`unexpected ${call.method} ${call.url}`)
        })
        const user = userEvent.setup()
        render(<App />)
        await upload(user)
        await screen.findByRole('cell', { name: 'Create' })
        await user.click(screen.getByRole('button', { name: 'Apply import' }))

        expect(await screen.findByRole('heading', { name: 'Applied result' })).toBeInTheDocument()
        expect(await screen.findByRole('cell', { name: 'Stale source' })).toBeInTheDocument()
        expect(screen.queryByRole('cell', { name: 'Create' })).not.toBeInTheDocument()
        expect(screen.getByRole('status')).toHaveTextContent('Import applied.')
        expect(screen.getByRole('listitem', { current: 'step' })).toHaveTextContent('Results')
        expect(screen.getByRole('button', { name: 'Apply import' })).toBeDisabled()
    })

    it('shows an apply failure and keeps the preview', async () => {
        installFetch((call) => {
            if (call.method === 'POST' && call.url === '/imports') {
                return jsonResponse({ session_id: SESSION }, 201)
            }

            if (call.url.startsWith(`/imports/${SESSION}/rows?`)) {
                return page([{ line: 1, action: 'create', reason: 'ok' }], null)
            }

            if (call.method === 'POST' && call.url === `/imports/${SESSION}/apply`) {
                return jsonResponse({ error: 'Import apply failed and was rolled back.' }, 500)
            }

            throw new Error(`unexpected ${call.method} ${call.url}`)
        })
        const user = userEvent.setup()
        render(<App />)
        await upload(user)
        await screen.findByRole('cell', { name: 'Create' })
        await user.click(screen.getByRole('button', { name: 'Apply import' }))

        expect(await screen.findByRole('alert')).toHaveTextContent('Import apply failed and was rolled back.')
        expect(screen.getByRole('heading', { name: 'Preview' })).toBeInTheDocument()
        expect(screen.getByRole('button', { name: 'Apply import' })).toBeEnabled()
    })

    it('links the session rejects.csv download', async () => {
        installFetch((call) => {
            if (call.method === 'POST' && call.url === '/imports') {
                return jsonResponse({ session_id: SESSION }, 201)
            }

            return page([{ line: 4, action: 'conflict', reason: 'role_conflict_in_file' }], null)
        })
        const user = userEvent.setup()
        render(<App />)
        await upload(user)

        const link = await screen.findByRole('link', { name: 'Download rejects.csv' })
        expect(link).toHaveAttribute('href', `/imports/${SESSION}/rejects.csv`)
        expect(link).toHaveAttribute('download', 'rejects.csv')
        await waitFor(() => {
            expect(screen.getByRole('cell', { name: 'Role conflict in file' })).toBeInTheDocument()
        })
    })
})
