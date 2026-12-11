import { apiClient } from './apiClient'

export interface DataSourceItem {
  source_id: string
  name: string
  owner: string
  url: string
  licence_name: string
  licence_status?: string
  licence_url: string | null
  attribution_text: string
  robots_result: string
  terms_checked_on: string
  terms_notes: string
  is_allowed: number
  updated_at: string | null
  updated_display: string
  row_count: number
  last_run_status: string
  last_run_at: string | null
  last_error: string | null
}

export interface DestinationSourceCheck {
  destination_id: number
  destination_name: string
  tamil_name: string | null
  hindi_name: string | null
  lat: number | string | null
  lon: number | string | null
  distance_m: number | null
  osm_id: string | null
  wikidata_qid: string | null
  coord_flagged: number
  diff_summary: string
  source_url: string
  licence: string
  attribution: string
  fetched_at: string
  verified_on: string | null
}

export interface DestinationNoteItem {
  destination_id: number | null
  destination_name: string
  note_type: string
  note_text: string
  source_name: string
  source_url: string
  licence: string
  attribution: string
  fetched_at: string
}

export interface StagedReviewItem {
  staging_id: number
  destination_id: number
  destination_name: string
  source_name: string
  source_url: string
  licence: string
  attribution: string
  fetched_at: string
  verified_on: string | null
  validation_result: string
  match_confidence: string
  distance_m: number | null
  coord_flagged: number
  approval_status: 'pending_review' | 'flagged_manual_review' | 'approved' | 'rejected' | string
  diff_summary: string
  name_ta_conflict?: boolean
  name_hi_conflict?: boolean
  existing: {
    name: string
    name_ta: string | null
    name_hi: string | null
    latitude: number | null
    longitude: number | null
    source_url: string | null
    verified_on: string | null
  }
  proposed: {
    wikidata_english_label: string | null
    tamil_name: string | null
    hindi_name: string | null
    lat: number | null
    lon: number | null
    wikidata_qid: string | null
    osm_id: string | null
  }
}

export interface ApprovalAuditItem {
  id: number
  staging_id: number
  destination_id: number
  action: string
  approved_by_user_id: number
  approved_by_name: string
  source_id: string
  source_url: string
  applied_fields: string
  review_note: string | null
  created_at: string
}

export const dataSourcesService = {
  async listSources(): Promise<DataSourceItem[]> {
    const res = await apiClient.get<{ status: string; sources: DataSourceItem[] }>('/data-sources.php')
    return res.data.sources || []
  },
  async getDestinationSources(destinationId?: number): Promise<{
    destination_checks: DestinationSourceCheck[]
    notes: DestinationNoteItem[]
  }> {
    const res = await apiClient.get<{
      status: string
      destination_checks: DestinationSourceCheck[]
      notes: DestinationNoteItem[]
    }>('/destination-sources.php', {
      params: destinationId ? { destination_id: destinationId } : undefined,
    })
    return {
      destination_checks: res.data.destination_checks || [],
      notes: res.data.notes || [],
    }
  },
  async listStagedReview(statusFilter = 'all'): Promise<{
    staged_records: StagedReviewItem[]
    audit_trail: ApprovalAuditItem[]
  }> {
    const res = await apiClient.get<{
      status: string
      staged_records: StagedReviewItem[]
      audit_trail: ApprovalAuditItem[]
    }>('/destination-sources.php', {
      params: { mode: 'review', status: statusFilter },
    })
    return {
      staged_records: res.data.staged_records || [],
      audit_trail: res.data.audit_trail || [],
    }
  },
  async reviewStagedRecord(payload: {
    action: 'approve' | 'reject' | 'apply_coordinates'
    staging_id: number
    confirm_flagged?: boolean
    confirm_coordinates?: boolean
    name_ta_choice?: 'keep' | 'replace'
    name_hi_choice?: 'keep' | 'replace'
    note?: string
  }): Promise<{ status: string; message: string; approval_status?: string }> {
    const res = await apiClient.post<{ status: string; message: string; approval_status?: string }>(
      '/destination-sources.php',
      payload
    )
    return res.data
  },
}
