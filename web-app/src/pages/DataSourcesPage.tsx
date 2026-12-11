import { useEffect, useState } from 'react'
import { Check, Database, ExternalLink, RefreshCw, ShieldAlert, ShieldCheck, X } from 'lucide-react'
import { Badge, Button, Card, Modal, Skeleton } from '../components/ui'
import { extractApiError } from '../services/apiClient'
import {
  dataSourcesService,
  type ApprovalAuditItem,
  type DataSourceItem,
  type StagedReviewItem,
} from '../services/dataSourcesService'
import { useAuth } from '../store/AuthContext'

function statusTone(status: string): 'teal' | 'amber' | 'red' | 'slate' {
  if (status === 'approved') return 'teal'
  if (status === 'flagged_manual_review') return 'amber'
  if (status === 'rejected') return 'red'
  return 'slate'
}

export default function DataSourcesPage() {
  const { user } = useAuth()
  const isAdmin = Number(user?.is_admin) === 1

  const [sources, setSources] = useState<DataSourceItem[]>([])
  const [staged, setStaged] = useState<StagedReviewItem[]>([])
  const [audit, setAudit] = useState<ApprovalAuditItem[]>([])
  const [statusFilter, setStatusFilter] = useState<string>('all')
  const [selected, setSelected] = useState<StagedReviewItem | null>(null)
  const [confirmFlagged, setConfirmFlagged] = useState(false)
  const [confirmCoords, setConfirmCoords] = useState(false)
  const [nameTaChoice, setNameTaChoice] = useState<'keep' | 'replace'>('keep')
  const [nameHiChoice, setNameHiChoice] = useState<'keep' | 'replace'>('keep')
  const [reviewNote, setReviewNote] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [actionFeedback, setActionFeedback] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = async (filter = statusFilter) => {
    setLoading(true)
    setError('')
    try {
      const list = await dataSourcesService.listSources()
      setSources(list)
      if (isAdmin) {
        const rev = await dataSourcesService.listStagedReview(filter)
        setStaged(rev.staged_records)
        setAudit(rev.audit_trail)
      } else {
        setStaged([])
        setAudit([])
      }
    } catch (err) {
      setError(extractApiError(err, 'Failed to load data sources.'))
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load(statusFilter)
  }, [statusFilter, isAdmin])

  const openDetail = (item: StagedReviewItem) => {
    setSelected(item)
    setConfirmFlagged(false)
    setConfirmCoords(false)
    setNameTaChoice('keep')
    setNameHiChoice('keep')
    setReviewNote('')
    setActionFeedback('')
  }

  const handleDecision = async (action: 'approve' | 'reject' | 'apply_coordinates') => {
    if (!selected || !isAdmin) return
    setSubmitting(true)
    setActionFeedback('')
    try {
      const res = await dataSourcesService.reviewStagedRecord({
        action,
        staging_id: selected.staging_id,
        confirm_flagged: confirmFlagged,
        confirm_coordinates: confirmCoords,
        name_ta_choice: nameTaChoice,
        name_hi_choice: nameHiChoice,
        note: reviewNote.trim() || undefined,
      })
      setActionFeedback(res.message)
      setSelected(null)
      await load(statusFilter)
    } catch (err) {
      setActionFeedback(extractApiError(err, `Failed to execute ${action}.`))
    } finally {
      setSubmitting(false)
    }
  }

  const isLocked = selected?.approval_status === 'approved' || selected?.approval_status === 'rejected'
  const needsFlagConfirm = selected?.approval_status === 'flagged_manual_review' || selected?.coord_flagged === 1
  const canApplyCoords =
    selected !== null &&
    selected.distance_m !== null &&
    selected.distance_m < 500 &&
    selected.coord_flagged === 0 &&
    selected.proposed.lat !== null &&
    selected.proposed.lon !== null

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 flex items-center gap-2">
            <Database className="w-6 h-6 text-teal-700" /> Verified Data Sources &amp; Licences
          </h1>
          <p className="text-sm text-slate-600 mt-1">
            Where Semmozhi&apos;s weather, multilingual names, travel notes, and transit checks come from.
          </p>
        </div>
        <button
          type="button"
          onClick={() => load(statusFilter)}
          className="inline-flex items-center gap-1.5 text-sm font-medium text-teal-700 hover:underline"
        >
          <RefreshCw className="w-4 h-4" /> Refresh
        </button>
      </div>

      {error && (
        <div className="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}

      {actionFeedback && !selected && (
        <div className="rounded-xl bg-teal-50 border border-teal-200 px-4 py-3 text-sm text-teal-800">
          {actionFeedback}
        </div>
      )}

      {loading ? (
        <div className="grid gap-4">
          <Skeleton className="h-32 w-full rounded-2xl" />
          <Skeleton className="h-32 w-full rounded-2xl" />
        </div>
      ) : sources.length === 0 ? (
        <Card>
          <p className="text-sm text-slate-600">No data sources registered yet. Run the collector pipeline first.</p>
        </Card>
      ) : (
        <div className="grid gap-4">
          {sources.map((s) => {
            const ok = s.last_run_status === 'success'
            const skipped = s.is_allowed === 0 || s.last_run_status === 'skipped'
            return (
              <Card key={s.source_id} className="space-y-2.5">
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <div className="flex flex-wrap items-center gap-2">
                      <h2 className="font-bold text-slate-900 text-base">{s.name}</h2>
                      <Badge tone={ok ? 'teal' : skipped ? 'amber' : 'slate'}>
                        {s.last_run_status.toUpperCase()}
                      </Badge>
                      <Badge tone="slate">{s.row_count} rows</Badge>
                    </div>
                    <div className="text-xs text-slate-500 mt-0.5">{s.owner}</div>
                  </div>
                  <a
                    href={s.url}
                    target="_blank"
                    rel="noreferrer"
                    className="text-xs text-teal-700 hover:underline inline-flex items-center gap-1"
                  >
                    Source URL <ExternalLink className="w-3.5 h-3.5" />
                  </a>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-2 text-xs text-slate-700 bg-slate-50 rounded-xl p-3 border border-slate-200/70">
                  <div>
                    <span className="font-semibold">Licence:</span> {s.licence_name}
                    {s.licence_status && <span className="ml-1 text-slate-500">({s.licence_status})</span>}
                  </div>
                  <div>
                    <span className="font-semibold">Attribution:</span> {s.attribution_text}
                  </div>
                  <div>
                    <span className="font-semibold">robots.txt:</span> {s.robots_result}
                  </div>
                  <div>
                    <span className="font-semibold">Last updated:</span> {s.updated_display}
                  </div>
                </div>

                <div className="flex items-start gap-2 text-xs text-slate-600">
                  {skipped ? (
                    <ShieldAlert className="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                  ) : (
                    <ShieldCheck className="w-4 h-4 text-teal-700 shrink-0 mt-0.5" />
                  )}
                  <span>
                    <strong className="text-slate-700">Terms ({s.terms_checked_on}):</strong> {s.terms_notes}
                  </span>
                </div>
              </Card>
            )
          })}
        </div>
      )}

      {/* Admin-only Review Queue, Audit Trail & Detail Modal */}
      {isAdmin && (
        <>
          <Card className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 className="font-bold text-slate-900 text-lg">Wikidata Staging Review Queue</h2>
                <p className="text-xs text-slate-500">
                  Admin reviewer controls. Coordinates are never auto-applied on approval.
                </p>
              </div>
              <div className="flex flex-wrap gap-1.5">
                {['all', 'pending_review', 'flagged_manual_review', 'approved', 'rejected'].map((st) => (
                  <button
                    key={st}
                    type="button"
                    onClick={() => setStatusFilter(st)}
                    className={`px-2.5 py-1 rounded-full text-xs font-medium border ${
                      statusFilter === st
                        ? 'bg-teal-700 text-white border-teal-700'
                        : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
                    }`}
                  >
                    {st}
                  </button>
                ))}
              </div>
            </div>

            {staged.length === 0 ? (
              <p className="text-xs text-slate-500 py-3">No staged records match this filter.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-left text-xs border-collapse">
                  <thead>
                    <tr className="border-b border-slate-200 text-slate-500">
                      <th className="py-2 pr-3 font-semibold">Destination</th>
                      <th className="py-2 pr-3 font-semibold">Source</th>
                      <th className="py-2 pr-3 font-semibold">Status</th>
                      <th className="py-2 pr-3 font-semibold">Match Confidence</th>
                      <th className="py-2 text-right font-semibold">Review</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {staged.map((item) => (
                      <tr key={item.staging_id} className="hover:bg-slate-50">
                        <td className="py-2.5 pr-3 font-medium text-slate-900">
                          {item.destination_name}
                          {item.distance_m !== null && (
                            <span className="ml-1.5 text-[11px] text-slate-400">({item.distance_m} m)</span>
                          )}
                        </td>
                        <td className="py-2.5 pr-3 text-slate-600">
                          {item.source_name} ({item.proposed.wikidata_qid || '--'})
                        </td>
                        <td className="py-2.5 pr-3">
                          <Badge tone={statusTone(item.approval_status)}>{item.approval_status}</Badge>
                        </td>
                        <td className="py-2.5 pr-3 text-slate-700">{item.match_confidence}</td>
                        <td className="py-2.5 text-right">
                          <Button type="button" variant="secondary" onClick={() => openDetail(item)}>
                            Review
                          </Button>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Card>

          {audit.length > 0 && (
            <Card className="space-y-3">
              <h2 className="font-bold text-slate-900 text-sm">Recent Approval Audit Trail</h2>
              <div className="space-y-1.5 text-xs text-slate-600">
                {audit.slice(0, 8).map((a) => (
                  <div key={a.id} className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-1.5">
                    <span>
                      <strong className="uppercase">{a.action}</strong> destination #{a.destination_id} ({a.applied_fields}) by{' '}
                      <strong>{a.approved_by_name}</strong>
                    </span>
                    <span className="text-[11px] text-slate-400">{a.created_at}</span>
                  </div>
                ))}
              </div>
            </Card>
          )}

          <Modal
            open={Boolean(selected)}
            onClose={() => setSelected(null)}
            title={selected ? `Review: ${selected.destination_name}` : ''}
          >
            {selected && (
              <div className="space-y-4 text-xs sm:text-sm">
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-1">
                    <div className="font-bold text-slate-900">Existing Value</div>
                    <div>Name: {selected.existing.name}</div>
                    <div>Tamil: {selected.existing.name_ta || '(empty)'}</div>
                    <div>Hindi: {selected.existing.name_hi || '(empty)'}</div>
                    <div>
                      Coords: {selected.existing.latitude ?? '--'}, {selected.existing.longitude ?? '--'}
                    </div>
                    <div className="truncate">Source URL: {selected.existing.source_url || '(empty)'}</div>
                    <div>Verified on: {selected.existing.verified_on || '--'}</div>
                  </div>

                  <div className="rounded-xl border border-teal-200 bg-teal-50/40 p-3 space-y-1">
                    <div className="font-bold text-teal-900">Proposed Value (Wikidata)</div>
                    <div>English: {selected.proposed.wikidata_english_label || '--'}</div>
                    <div>Tamil: {selected.proposed.tamil_name || '(none — existing kept)'}</div>
                    <div>Hindi: {selected.proposed.hindi_name || '(none — existing kept)'}</div>
                    <div>
                      Coords (comparison only): {selected.proposed.lat ?? '--'}, {selected.proposed.lon ?? '--'}
                    </div>
                    <div>QID: {selected.proposed.wikidata_qid || '--'}</div>
                    <div>OSM ID: {selected.proposed.osm_id || '--'}</div>
                  </div>
                </div>

                {!isLocked && (selected.name_ta_conflict || selected.name_hi_conflict) && (
                  <div className="rounded-xl border border-amber-200 bg-amber-50/70 p-3 space-y-2 text-xs">
                    <div className="font-bold text-amber-950">Field-Level Name Conflict Resolution</div>
                    {selected.name_ta_conflict && (
                      <div className="flex flex-wrap items-center gap-3">
                        <span className="font-semibold">Tamil name:</span>
                        <label className="inline-flex items-center gap-1 cursor-pointer">
                          <input
                            type="radio"
                            name="nameTaChoice"
                            checked={nameTaChoice === 'keep'}
                            onChange={() => setNameTaChoice('keep')}
                          />
                          Keep existing ({selected.existing.name_ta})
                        </label>
                        <label className="inline-flex items-center gap-1 cursor-pointer">
                          <input
                            type="radio"
                            name="nameTaChoice"
                            checked={nameTaChoice === 'replace'}
                            onChange={() => setNameTaChoice('replace')}
                          />
                          Use Wikidata ({selected.proposed.tamil_name})
                        </label>
                      </div>
                    )}
                    {selected.name_hi_conflict && (
                      <div className="flex flex-wrap items-center gap-3">
                        <span className="font-semibold">Hindi name:</span>
                        <label className="inline-flex items-center gap-1 cursor-pointer">
                          <input
                            type="radio"
                            name="nameHiChoice"
                            checked={nameHiChoice === 'keep'}
                            onChange={() => setNameHiChoice('keep')}
                          />
                          Keep existing ({selected.existing.name_hi})
                        </label>
                        <label className="inline-flex items-center gap-1 cursor-pointer">
                          <input
                            type="radio"
                            name="nameHiChoice"
                            checked={nameHiChoice === 'replace'}
                            onChange={() => setNameHiChoice('replace')}
                          />
                          Use Wikidata ({selected.proposed.hindi_name})
                        </label>
                      </div>
                    )}
                  </div>
                )}

                <div className="rounded-xl border border-slate-200 p-3 space-y-1 text-xs text-slate-700">
                  <div>
                    <strong>Validation:</strong> {selected.validation_result}
                  </div>
                  <div>
                    <strong>Coordinate Difference:</strong>{' '}
                    {selected.distance_m !== null ? `${selected.distance_m} m` : 'N/A'} |{' '}
                    <strong>Match Confidence:</strong> {selected.match_confidence}
                  </div>
                  <div>
                    <strong>Source:</strong>{' '}
                    <a href={selected.source_url} target="_blank" rel="noreferrer" className="text-teal-700 hover:underline">
                      {selected.source_url}
                    </a>{' '}
                    (Fetched: {selected.fetched_at})
                  </div>
                </div>

                {needsFlagConfirm && !isLocked && (
                  <label className="flex items-start gap-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950 cursor-pointer">
                    <input
                      type="checkbox"
                      checked={confirmFlagged}
                      onChange={(e) => setConfirmFlagged(e.target.checked)}
                      className="mt-0.5"
                    />
                    <span>
                      This record is flagged for manual review ({selected.validation_result}). I have verified the diff and
                      explicitly confirm publishing it.
                    </span>
                  </label>
                )}

                {canApplyCoords && (
                  <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-2 text-xs">
                    <label className="flex items-start gap-2 cursor-pointer">
                      <input
                        type="checkbox"
                        checked={confirmCoords}
                        onChange={(e) => setConfirmCoords(e.target.checked)}
                        className="mt-0.5"
                      />
                      <span>
                        <strong>Optional: Apply Coordinates</strong> (delta {selected.distance_m} m &lt; 500 m). Separate from
                        Approve; off by default.
                      </span>
                    </label>
                    {confirmCoords && (
                      <Button
                        type="button"
                        variant="secondary"
                        disabled={submitting}
                        onClick={() => handleDecision('apply_coordinates')}
                      >
                        Apply Coordinates Separately
                      </Button>
                    )}
                  </div>
                )}

                {!isLocked && (
                  <div>
                    <label className="block text-xs font-medium text-slate-700 mb-1">Review note (optional)</label>
                    <input
                      type="text"
                      value={reviewNote}
                      onChange={(e) => setReviewNote(e.target.value)}
                      placeholder="e.g. Confirmed Tamil/Hindi labels"
                      className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                    />
                  </div>
                )}

                {actionFeedback && (
                  <div className="rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-xs text-red-700">
                    {actionFeedback}
                  </div>
                )}

                <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-200">
                  {!isLocked ? (
                    <>
                      <Button
                        type="button"
                        variant="secondary"
                        disabled={submitting}
                        onClick={() => handleDecision('reject')}
                      >
                        <X className="w-4 h-4 mr-1" /> Reject
                      </Button>
                      <Button
                        type="button"
                        disabled={submitting || (needsFlagConfirm && !confirmFlagged)}
                        onClick={() => handleDecision('approve')}
                      >
                        <Check className="w-4 h-4 mr-1" /> Approve
                      </Button>
                    </>
                  ) : (
                    <Badge tone={statusTone(selected.approval_status)}>Already {selected.approval_status}</Badge>
                  )}
                </div>
              </div>
            )}
          </Modal>
        </>
      )}
    </div>
  )
}
