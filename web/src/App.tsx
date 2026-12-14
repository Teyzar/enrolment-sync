import { type FormEvent, useEffect, useRef, useState } from 'react'
import {
    ACTIONS,
    ApiError,
    PAGE_LIMIT,
    REASONS,
    applyImport,
    createImport,
    fetchPage,
    rejectsPath,
    type PreviewRow,
} from './api'

type View = 'preview' | 'result'

type Query = {
    after: number
    action: string
    reason: string
}

const INITIAL_QUERY: Query = { after: 0, action: '', reason: '' }

export function App() {
    const [sessionId, setSessionId] = useState<string | null>(null)
    const [view, setView] = useState<View>('preview')
    const [query, setQuery] = useState<Query>(INITIAL_QUERY)
    const [backstack, setBackstack] = useState<number[]>([])
    const [rows, setRows] = useState<PreviewRow[]>([])
    const [nextAfter, setNextAfter] = useState<number | null>(null)
    const [loading, setLoading] = useState(false)
    const [busy, setBusy] = useState(false)
    const [notice, setNotice] = useState<string | null>(null)
    const [error, setError] = useState<string | null>(null)
    const headingRef = useRef<HTMLHeadingElement>(null)
    const request = useRef(0)

    useEffect(() => {
        if (sessionId === null) {
            return
        }

        const requestId = ++request.current
        setLoading(true)
        setRows([])
        setNextAfter(null)

        fetchPage(sessionId, view === 'result' ? 'result' : 'rows', {
            after: query.after,
            action: query.action,
            reason: query.reason,
        })
            .then((page) => {
                if (request.current !== requestId) {
                    return
                }

                setRows(page.rows)
                setNextAfter(page.nextAfter)
                setError(null)
            })
            .catch((caught: unknown) => {
                if (request.current !== requestId) {
                    return
                }

                setRows([])
                setNextAfter(null)
                setError(messageFrom(caught))
            })
            .finally(() => {
                if (request.current === requestId) {
                    setLoading(false)
                }
            })
    }, [sessionId, view, query])

    useEffect(() => {
        headingRef.current?.focus()
    }, [sessionId])

    async function onUpload(event: FormEvent<HTMLFormElement>) {
        event.preventDefault()
        const field = event.currentTarget.elements.namedItem('file')
        const file = field instanceof HTMLInputElement ? field.files?.item(0) ?? null : null
        if (file === null || file.size === 0) {
            setNotice(null)
            setError('Choose a CSV file to upload.')
            return
        }

        setBusy(true)
        setError(null)
        setNotice('Uploading CSV…')
        try {
            const createdId = await createImport(file)
            setSessionId(createdId)
            setView('preview')
            setBackstack([])
            setQuery(INITIAL_QUERY)
            setNotice('Preview ready.')
        } catch (caught) {
            setNotice(null)
            setError(messageFrom(caught))
        } finally {
            setBusy(false)
        }
    }

    function onFilter(event: FormEvent<HTMLFormElement>) {
        event.preventDefault()
        const data = new FormData(event.currentTarget)
        setBackstack([])
        setQuery({
            after: 0,
            action: stringField(data.get('action')),
            reason: stringField(data.get('reason')),
        })
    }

    function onNext() {
        if (nextAfter === null) {
            return
        }

        setBackstack((stack) => [...stack, query.after])
        setQuery((current) => ({ ...current, after: nextAfter }))
    }

    function onPrevious() {
        const previous = backstack[backstack.length - 1]
        if (previous === undefined) {
            return
        }

        setBackstack((stack) => stack.slice(0, -1))
        setQuery((current) => ({ ...current, after: previous }))
    }

    async function onApply() {
        if (sessionId === null) {
            return
        }

        setBusy(true)
        setError(null)
        setNotice('Applying import…')
        try {
            await applyImport(sessionId)
            setView('result')
            setBackstack([])
            setQuery((current) => ({ ...current, after: 0 }))
            setNotice('Import applied.')
        } catch (caught) {
            setNotice(null)
            setError(messageFrom(caught))
        } finally {
            setBusy(false)
        }
    }

    const controlsDisabled = busy || loading

    return (
        <main>
            <h1>Enrolment sync</h1>
            <p className="lede">Upload a CSV, review the preview, then apply that session.</p>

            <form onSubmit={onUpload}>
                <label htmlFor="enrolment-csv">
                    Enrolment CSV
                    <input id="enrolment-csv" name="file" type="file" accept=".csv,text/csv" />
                </label>
                <button type="submit" disabled={busy}>
                    Upload and preview
                </button>
            </form>

            {notice !== null && (
                <p className="notice" role="status">
                    {notice}
                </p>
            )}
            {error !== null && (
                <p className="alert" role="alert">
                    {error}
                </p>
            )}

            {sessionId !== null && (
                <section aria-busy={loading} aria-labelledby="rows-heading">
                    <h2 id="rows-heading" tabIndex={-1} ref={headingRef}>
                        {view === 'result' ? 'Applied result' : 'Preview'}
                    </h2>
                    <p className="session">Session {sessionId}</p>

                    <form onSubmit={onFilter}>
                        <label htmlFor="action-filter">
                            Action
                            <select id="action-filter" name="action" defaultValue="">
                                <option value="">Any action</option>
                                {ACTIONS.map((action) => (
                                    <option key={action} value={action}>
                                        {action}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label htmlFor="reason-filter">
                            Reason
                            <select id="reason-filter" name="reason" defaultValue="">
                                <option value="">Any reason</option>
                                {REASONS.map((reason) => (
                                    <option key={reason} value={reason}>
                                        {reason}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <button type="submit" disabled={controlsDisabled}>
                            Show rows
                        </button>
                    </form>

                    {loading ? (
                        <p role="status">Loading rows…</p>
                    ) : rows.length === 0 ? (
                        error === null ? <p className="empty">No rows match these filters.</p> : null
                    ) : (
                        <table>
                            <caption>
                                {view === 'result' ? 'Applied rows' : 'Preview rows'}
                                {query.after > 0 ? ` after line ${query.after}` : ''}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">Line</th>
                                    <th scope="col">Action</th>
                                    <th scope="col">Reason</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row) => (
                                    <tr key={row.line}>
                                        <td>{row.line}</td>
                                        <td>{row.action}</td>
                                        <td>{row.reason}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}

                    <nav className="toolbar" aria-label="Pagination">
                        <button
                            type="button"
                            className="secondary"
                            onClick={onPrevious}
                            disabled={controlsDisabled || backstack.length === 0}
                        >
                            Previous page
                        </button>
                        <button
                            type="button"
                            className="secondary"
                            onClick={onNext}
                            disabled={controlsDisabled || nextAfter === null}
                        >
                            Next page
                        </button>
                    </nav>

                    <div className="toolbar">
                        <button type="button" onClick={onApply} disabled={controlsDisabled || view === 'result'}>
                            Apply import
                        </button>
                        <a className="button secondary" href={rejectsPath(sessionId)} download="rejects.csv">
                            Download rejects.csv
                        </a>
                    </div>
                    <p className="session">Each page requests at most {PAGE_LIMIT} rows.</p>
                </section>
            )}
        </main>
    )
}

function stringField(value: FormDataEntryValue | null): string {
    return typeof value === 'string' ? value : ''
}

function messageFrom(caught: unknown): string {
    if (caught instanceof ApiError || caught instanceof Error) {
        return caught.message
    }

    return 'The import service failed.'
}
