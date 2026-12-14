export const SYNC_CLIENT_REV = '6279b67c'

export const PAGE_LIMIT = 20

export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const

export const REASONS = [
    'ok',
    'invalid_email',
    'missing_field',
    'bad_date',
    'ends_before_start',
    'role_conflict_in_file',
    'stale_source',
    'duplicate_in_file',
] as const

export type PreviewRow = {
    line: number
    action: string
    reason: string
}

export type PreviewPage = {
    sessionId: string
    rows: PreviewRow[]
    nextAfter: number | null
}

export type PageQuery = {
    after: number
    action: string
    reason: string
}

export class ApiError extends Error {
    readonly status: number

    constructor(message: string, status: number) {
        super(message)
        this.name = 'ApiError'
        this.status = status
    }
}

export function rejectsPath(sessionId: string): string {
    return `/imports/${encodeURIComponent(sessionId)}/rejects.csv`
}

export async function createImport(file: File): Promise<string> {
    const body = new FormData()
    body.append('file', file)
    const payload = await requestJson('/imports', { method: 'POST', body })
    if (!isRecord(payload) || typeof payload.session_id !== 'string' || payload.session_id === '') {
        throw new ApiError('The import service returned an unreadable response.', 500)
    }

    return payload.session_id
}

export async function fetchPage(
    sessionId: string,
    view: 'rows' | 'result',
    query: PageQuery,
): Promise<PreviewPage> {
    const params = new URLSearchParams({
        after: String(query.after),
        limit: String(PAGE_LIMIT),
    })
    if (query.action !== '') {
        params.set('action', query.action)
    }
    if (query.reason !== '') {
        params.set('reason', query.reason)
    }

    const payload = await requestJson(
        `/imports/${encodeURIComponent(sessionId)}/${view}?${params.toString()}`,
    )
    if (!isRecord(payload) || !Array.isArray(payload.rows)) {
        throw new ApiError('The import service returned an unreadable response.', 500)
    }

    const rows: PreviewRow[] = []
    for (const row of payload.rows) {
        if (
            !isRecord(row) ||
            typeof row.line !== 'number' ||
            typeof row.action !== 'string' ||
            typeof row.reason !== 'string'
        ) {
            throw new ApiError('The import service returned an unreadable response.', 500)
        }

        rows.push({ line: row.line, action: row.action, reason: row.reason })
    }

    if (payload.next_after !== null && typeof payload.next_after !== 'number') {
        throw new ApiError('The import service returned an unreadable response.', 500)
    }

    return {
        sessionId,
        rows,
        nextAfter: payload.next_after,
    }
}

export async function applyImport(sessionId: string): Promise<void> {
    await requestJson(`/imports/${encodeURIComponent(sessionId)}/apply`, { method: 'POST' })
}

async function requestJson(path: string, init?: RequestInit): Promise<unknown> {
    const response = await fetch(path, init)
    const text = await response.text()
    let payload: unknown = null
    if (text !== '') {
        try {
            payload = JSON.parse(text) as unknown
        } catch {
            if (!response.ok) {
                throw new ApiError(`Request failed (${response.status}).`, response.status)
            }

            throw new ApiError('The import service returned an unreadable response.', response.status)
        }
    }

    if (!response.ok) {
        const message =
            isRecord(payload) && typeof payload.error === 'string' && payload.error !== ''
                ? payload.error
                : `Request failed (${response.status}).`
        throw new ApiError(message, response.status)
    }

    return payload
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null
}
