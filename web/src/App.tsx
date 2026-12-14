import { type ChangeEvent, type FormEvent, useEffect, useRef, useState } from 'react'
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

type StepId = 'upload' | 'preview' | 'apply' | 'result'

const INITIAL_QUERY: Query = { after: 0, action: '', reason: '' }

const STEPS: Array<{ id: StepId; label: string }> = [
    { id: 'upload', label: 'Upload' },
    { id: 'preview', label: 'Preview' },
    { id: 'apply', label: 'Apply' },
    { id: 'result', label: 'Results' },
]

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
    const [selectedFile, setSelectedFile] = useState<string | null>(null)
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

    function onFileChosen(event: ChangeEvent<HTMLInputElement>) {
        const chosen = event.target.files?.item(0) ?? null
        setSelectedFile(chosen !== null && chosen.size > 0 ? chosen.name : null)
    }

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
    const step = currentStep(sessionId, view, busy)
    const stepIndex = STEPS.findIndex((item) => item.id === step)

    return (
        <main>
            <header className="page-header">
                <p className="eyebrow">Data import</p>
                <h1>Enrolment sync</h1>
                <p className="lede">Upload a CSV, review the preview, then apply that session.</p>
            </header>

            <ol className="steps" aria-label="Import progress">
                {STEPS.map((item, index) => {
                    const state = index < stepIndex ? 'done' : index === stepIndex ? 'current' : 'upcoming'
                    return (
                        <li key={item.id} className={`step step-${state}`} aria-current={state === 'current' ? 'step' : undefined}>
                            <span className="step-index" aria-hidden="true">
                                {index + 1}
                            </span>
                            <span>{item.label}</span>
                            {state === 'done' && <span className="visually-hidden">Complete</span>}
                        </li>
                    )
                })}
            </ol>

            <section className="panel" aria-labelledby="upload-heading">
                <div className="panel-heading">
                    <h2 id="upload-heading">Upload</h2>
                    <p>The file is sent to the preview service. Nothing is written until you apply.</p>
                </div>
                <form className="upload-form" onSubmit={onUpload}>
                    <div className={selectedFile === null ? 'upload-box' : 'upload-box is-selected'}>
                        <label htmlFor="enrolment-csv">Enrolment CSV</label>
                        <input
                            id="enrolment-csv"
                            name="file"
                            type="file"
                            accept=".csv,text/csv"
                            onChange={onFileChosen}
                            aria-describedby="selected-file"
                        />
                        <p id="selected-file" className="file-name">
                            {selectedFile === null ? 'No file selected.' : selectedFile}
                        </p>
                    </div>
                    <button type="submit" disabled={busy}>
                        Upload and preview
                    </button>
                </form>
            </section>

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
                <section className="panel" aria-busy={loading} aria-labelledby="rows-heading">
                    <div className="panel-heading">
                        <div className="panel-heading-copy">
                            <h2 id="rows-heading" tabIndex={-1} ref={headingRef}>
                                {view === 'result' ? 'Applied result' : 'Preview'}
                            </h2>
                            <p>
                                {view === 'result'
                                    ? 'These rows are the outcome recorded when this session was applied.'
                                    : 'Review what would change. Applying writes this session.'}
                            </p>
                        </div>
                        <a className="button secondary download" href={rejectsPath(sessionId)} download="rejects.csv">
                            <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                                <path d="M8 2.25v7.1" />
                                <path d="M5.1 6.9 8 9.8l2.9-2.9" />
                                <path d="M3 13.25h10" />
                            </svg>
                            Download rejects.csv
                        </a>
                    </div>

                    <form className="filters" onSubmit={onFilter}>
                        <fieldset disabled={controlsDisabled}>
                            <legend>Filters</legend>
                            <div className="filter-fields">
                                <label htmlFor="action-filter">
                                    Action
                                    <select id="action-filter" name="action" defaultValue="">
                                        <option value="">Any action</option>
                                        {ACTIONS.map((action) => (
                                            <option key={action} value={action}>
                                                {presentCode(action)}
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
                                                {presentCode(reason)}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <button type="submit">Show rows</button>
                            </div>
                        </fieldset>
                    </form>

                    {loading ? (
                        <p className="loading" role="status">
                            Loading rows…
                        </p>
                    ) : rows.length === 0 ? (
                        error === null ? <p className="empty">No rows match these filters.</p> : null
                    ) : (
                        <div className="table-wrap">
                            <table>
                                <caption>
                                    {view === 'result' ? 'Applied rows' : 'Preview rows'}
                                    {query.after > 0 ? ` after line ${query.after}` : ''}
                                    {`. ${rows.length} on this page.`}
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
                                            <td className="line">{row.line}</td>
                                            <td>
                                                <span className={badgeClass(row.action)}>{presentCode(row.action)}</span>
                                            </td>
                                            <td className="reason">{presentCode(row.reason)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    <div className="panel-footer">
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
                            <p className="page-note">Each page requests at most {PAGE_LIMIT} rows.</p>
                        </nav>

                        <div className="toolbar actions">
                            <button type="button" onClick={onApply} disabled={controlsDisabled || view === 'result'}>
                                Apply import
                            </button>
                        </div>
                    </div>
                </section>
            )}
        </main>
    )
}

function currentStep(sessionId: string | null, view: View, busy: boolean): StepId {
    if (view === 'result') {
        return 'result'
    }

    if (sessionId !== null && busy) {
        return 'apply'
    }

    if (sessionId !== null) {
        return 'preview'
    }

    return 'upload'
}

function presentCode(code: string): string {
    if (code === 'ok') {
        return 'OK'
    }

    const words = code.split('_')
    return words
        .map((word, index) => (index === 0 ? word.charAt(0).toUpperCase() + word.slice(1) : word))
        .join(' ')
}

function badgeClass(action: string): string {
    if (action === 'create' || action === 'update' || action === 'unchanged' || action === 'skip' || action === 'conflict') {
        return `badge badge-${action}`
    }

    return 'badge'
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
