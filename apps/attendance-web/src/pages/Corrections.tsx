import { Link, useSearchParams } from 'react-router-dom';
import { useCallback, useEffect, useState } from 'react';
import { api, describeError } from '../api';
import { ArrowLeft } from 'lucide-react';
import { useAuth } from '../auth';
import { routeAccess } from '../navigation';
import Notice from '../components/Notice';

interface Correction {
  id: number;
  employee_id: string;
  employee_name: string | null;
  kind: 'add' | 'void' | 'replace';
  original_event: { type: string; at: string } | null;
  proposed_event_type: string | null;
  proposed_at: string | null;
  reason: string;
  status: 'pending' | 'approved' | 'rejected';
  requested_by: string | null;
  decided_by: string | null;
  decision_note: string | null;
  created_at: string;
  can_decide: boolean;
}

const KIND: Record<string, string> = { add: 'Add missing punch', void: 'Remove punch', replace: 'Replace punch' };

export default function Corrections() {
  const { user, may } = useAuth();
  const [params] = useSearchParams();
  const mine = params.has('mine');
  // One request, opened from My Approvals.
  const target = Number(params.get('request')) || 0;
  const [status, setStatus] = useState(!mine && may('attendance_review') ? 'pending' : 'all');
  const [items, setItems] = useState<Correction[]>([]);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const load = useCallback(async () => {
    try {
      setItems((await api<{ requests: Correction[] }>(`/corrections?mine=${mine ? 1 : 0}&status=${target ? 'all' : status}${target ? '&request=' + target : ''}`)).requests);
    } catch (e) {
      setError(describeError(e));
    }
  }, [status, mine, target]);

  useEffect(() => {
    load();
  }, [load]);

  async function decide(id: number, decision: 'approve' | 'reject') {
    setError('');
    setMessage('');
    let note: string | null = null;
    if (decision === 'reject') {
      note = window.prompt('Reason for rejecting this request (shown to the officer):');
      if (!note) return;
    }
    try {
      await api(`/corrections/${id}/decision`, { method: 'POST', body: { decision, note } });
      setMessage(decision === 'approve' ? 'Approved. A correction record was added; the original is preserved.' : 'Rejected.');
      window.dispatchEvent(new Event('approvals-changed'));
      load();
    } catch (e) {
      setError(describeError(e));
    }
  }

  return (
    <>
      <h1>{may('attendance_review') ? 'Correction requests' : 'My correction requests'}</h1>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{message}</Notice>
      {mine && <p>Showing my requests · <Link to="/corrections">All corrections</Link></p>}
      {!!target && <p className="actions">AC-{target} {routeAccess['/my-approvals'](user) && <Link className="button small" to="/my-approvals"><ArrowLeft size={14} aria-hidden />My Approvals</Link>} <Link className="button small" to="/corrections">All corrections</Link></p>}
      {!mine && !target && may('attendance_review') && <CardReviews />}
      {!target && <div className="toolbar">
        <label>
          Show
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="pending">Pending</option>
            <option value="approved">Approved</option>
            <option value="rejected">Rejected</option>
            <option value="all">All</option>
          </select>
        </label>
      </div>}
      {items.length === 0 ? (
        <p className="empty">{target ? 'This request is not available.' : 'No requests.'}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th scope="col">Requested</th>
                <th scope="col">Officer</th>
                <th scope="col">Change</th>
                <th scope="col">Reason</th>
                <th scope="col">Status</th>
                <th scope="col">Action</th>
              </tr>
            </thead>
            <tbody>
              {items.map((c) => (
                <tr key={c.id}>
                  <td>{c.created_at}</td>
                  <td>
                    {c.employee_name}
                    <br />
                    <small>{c.employee_id}</small>
                  </td>
                  <td>
                    <strong>{KIND[c.kind]}</strong>
                    {c.original_event && (
                      <div>
                        <small>
                          Was: {c.original_event.type} {c.original_event.at}
                        </small>
                      </div>
                    )}
                    {c.proposed_at && (
                      <div>
                        <small>
                          New: {c.proposed_event_type} {c.proposed_at}
                        </small>
                      </div>
                    )}
                  </td>
                  <td className="reason">{c.reason}</td>
                  <td>
                    <span className={`status status-${c.status}`}>{c.status}</span>
                    {c.decided_by && <div><small>by {c.decided_by}</small></div>}
                    {c.decision_note && <div><small>{c.decision_note}</small></div>}
                  </td>
                  <td>
                    {c.can_decide ? (
                      <div className="actions">
                        <button className="primary small" onClick={() => decide(c.id, 'approve')}>
                          Approve
                        </button>
                        <button className="danger small" onClick={() => decide(c.id, 'reject')}>
                          Reject
                        </button>
                      </div>
                    ) : (
                      '—'
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}

interface CardClockIn {
  id: string;
  employee_id: string;
  display_name: string | null;
  event_type: 'IN' | 'OUT';
  occurred_at: string;
  terminal: string | null;
  site: string | null;
  card_id: string | null;
  recorded_offline: boolean;
  face_result: 'not_checked' | 'match' | 'no_match' | 'no_face';
  face_score: number | null;
  /** The server's own check of the kiosk photo; decides whether a review is needed. */
  server_face_result: 'not_checked' | 'match' | 'no_match' | 'no_face' | null;
  server_face_score: number | null;
  clock_skew_seconds: number | null;
  has_reference_photo: boolean;
  reference_self_provided?: boolean;
  own: boolean;
  review: string;
  reviewed_by: string | null;
  reviewed_at: string | null;
  review_note: string | null;
  rejected_by: string | null;
  reopened_by: string | null;
  reopen_note: string | null;
  can_decide: boolean;
  /** Web clock-ins (1.1.25). */
  channel?: 'kiosk' | 'web';
  network_type?: 'onsite' | 'remote' | 'unknown' | null;
  prompt?: 'left' | 'right' | null;
  prompt_result?: 'passed' | 'failed' | 'no_face' | 'not_checked' | null;
  has_turn_photo?: boolean;
  photo_deleted?: boolean;
}

const NETWORK: Record<string, string> = { onsite: 'on site', remote: 'remote (VPN)', unknown: 'network not known' };
const TURN: Record<string, string> = { passed: 'seen', failed: 'not seen', no_face: 'no face found', not_checked: 'not checked' };

const FACE: Record<string, string> = {
  not_checked: 'not checked',
  match: 'match',
  no_match: 'no match',
  no_face: 'no face found',
};

const pct = (score: number | null) => (score !== null ? ` (${Math.round(score * 100)}%)` : '');

const REVIEW_BASE = '/attendance/api/v1/card-reviews';

/**
 * Card clock-ins whose photo check needs a person. The clock-in already counts; rejecting
 * it (not them, or someone else's card) stops it counting. A rejection made in error can be
 * reopened: it counts again and waits for a different reviewer.
 */
function CardReviews() {
  const [view, setView] = useState<'needs_review' | 'rejected'>('needs_review');
  const [items, setItems] = useState<CardClockIn[]>([]);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState('');

  const load = useCallback(async () => {
    try {
      setItems((await api<{ clock_ins: CardClockIn[] }>(`/card-reviews?status=${view}`)).clock_ins);
    } catch (e) {
      setError(describeError(e));
    }
  }, [view]);

  useEffect(() => {
    load();
  }, [load]);

  async function decide(c: CardClockIn, decision: 'accept' | 'reject') {
    let note: string | null = null;
    if (decision === 'reject') {
      note = window.prompt(`Why is this not ${c.display_name}? (shown in the audit trail)`);
      if (!note) return;
    }
    setBusy(c.id);
    setError('');
    setMessage('');
    try {
      await api(`/card-reviews/${c.id}/decision`, { method: 'POST', body: { decision, note } });
      setMessage(decision === 'accept' ? `${c.display_name}: ${c.event_type} at ${c.occurred_at} kept.` : `${c.display_name}: ${c.event_type} at ${c.occurred_at} no longer counts.`);
      load();
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy('');
    }
  }

  async function reopen(c: CardClockIn) {
    const reason = window.prompt(
      `Reopen ${c.display_name}'s ${c.event_type} at ${c.occurred_at}? It will count again and wait for another reviewer.\n\nReason (shown in the audit trail):`,
    );
    if (!reason) return;
    setBusy(c.id);
    setError('');
    setMessage('');
    try {
      const r = await api<{ possible_duplicate: boolean }>(`/card-reviews/${c.id}/reopen`, { method: 'POST', body: { reason } });
      setMessage(
        `${c.display_name}: ${c.event_type} at ${c.occurred_at} reopened and counts again. A reviewer other than ${c.reviewed_by} must decide it.` +
          (r.possible_duplicate ? ' Note: there is already another ' + c.event_type + ' within 30 minutes (for example a manual entry); remove one so it is not counted twice.' : ''),
      );
      load();
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy('');
    }
  }

  return (
    <section className="card">
      <h2>
        Clock-ins: photo check{' '}
        {view === 'needs_review' && items.length > 0 && <span className="badge">{items.length} waiting</span>}
      </h2>
      <div className="toolbar">
        <label>
          Show
          <select value={view} onChange={(e) => setView(e.target.value as 'needs_review' | 'rejected')}>
            <option value="needs_review">Waiting for a check</option>
            <option value="rejected">Rejected (not them)</option>
          </select>
        </label>
      </div>
      <p className="hint">
        Clock-ins at the kiosk or on the web that the photo check could not confirm. They already count. Compare the photos taken with
        the approved photo: <strong>Same person</strong> keeps it, <strong>Not them</strong> stops it counting. On the web, the second photo
        shows the head turned to one side, which guards against someone holding up a photo.
      </p>
      <Notice kind="error">{error}</Notice>
      <Notice kind="success">{message}</Notice>
      {items.length === 0 ? (
        <p className="muted">{view === 'rejected' ? 'No rejected clock-ins.' : 'Nothing to check.'}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th scope="col">Clock-in</th>
                <th scope="col">Photos taken</th>
                <th scope="col">Approved photo</th>
                <th scope="col">Details</th>
                <th scope="col">{view === 'rejected' ? 'Rejected' : 'Decision'}</th>
              </tr>
            </thead>
            <tbody>
              {items.map((c) => (
                <tr key={c.id}>
                  <td>
                    {c.display_name}
                    <br />
                    <small>{c.employee_id}</small>
                    <br />
                    <strong>{c.event_type}</strong> {c.occurred_at}
                  </td>
                  <td>
                    {c.photo_deleted ? (
                      <small>Photos deleted after 90 days</small>
                    ) : c.channel === 'web' ? (
                      <div className="review-photos">
                        <figure>
                          <img className="review-photo" src={`${REVIEW_BASE}/${c.id}/photo`} alt="Web clock-in photo, facing the camera" loading="lazy" />
                          <figcaption>1. Facing the camera</figcaption>
                        </figure>
                        {c.has_turn_photo && (
                          <figure>
                            <img className="review-photo" src={`${REVIEW_BASE}/${c.id}/turn-photo`} alt={`Web clock-in photo, asked to turn head ${c.prompt ?? ''}`} loading="lazy" />
                            <figcaption>2. Asked to turn {c.prompt}</figcaption>
                          </figure>
                        )}
                      </div>
                    ) : (
                      <img className="review-photo" src={`${REVIEW_BASE}/${c.id}/photo`} alt="Photo taken at the kiosk" loading="lazy" />
                    )}
                  </td>
                  <td>
                    {c.has_reference_photo ? (
                      <>
                        <img className="review-photo" src={`${REVIEW_BASE}/${c.id}/reference-photo`} alt="Approved photo" loading="lazy" />
                        {c.reference_self_provided && (
                          <small>
                            <br />
                            Taken by the officer, not yet confirmed by HR
                          </small>
                        )}
                      </>
                    ) : (
                      <small>No approved photo</small>
                    )}
                  </td>
                  <td>
                    <small>
                      {c.channel === 'web' ? (
                        <>
                          Web clock-in, {NETWORK[c.network_type ?? 'unknown']}
                          <br />
                          {c.prompt && (
                            <>
                              Head turn to the {c.prompt}: <strong>{TURN[c.prompt_result ?? 'not_checked']}</strong>
                              <br />
                            </>
                          )}
                        </>
                      ) : (
                        <>
                          {c.terminal} ({c.site})
                        </>
                      )}
                      <br />
                      {c.server_face_result && (
                        <>
                          <strong>
                            Face check: {FACE[c.server_face_result]}
                            {pct(c.server_face_score)}
                          </strong>
                          {c.server_face_result === 'not_checked' && ' (no usable approved photo)'}
                          <br />
                        </>
                      )}
                      {c.channel !== 'web' && (
                        <>
                          Kiosk: {FACE[c.face_result]}
                          {pct(c.face_score)}
                        </>
                      )}
                      {c.recorded_offline && (
                        <>
                          <br />
                          Recorded offline
                        </>
                      )}
                      {c.clock_skew_seconds !== null && Math.abs(c.clock_skew_seconds) > 300 && (
                        <>
                          <br />
                          <strong>Kiosk clock was {Math.round(c.clock_skew_seconds / 60)} min off</strong>
                        </>
                      )}
                    </small>
                  </td>
                  <td>
                    {c.reopened_by && (
                      <p>
                        <small>
                          Reopened by {c.reopened_by}: {c.reopen_note}
                          <br />
                          (rejected before by {c.rejected_by})
                        </small>
                      </p>
                    )}
                    {view === 'rejected' ? (
                      <>
                        <small>
                          By {c.reviewed_by}
                          {c.reviewed_at && ` on ${c.reviewed_at}`}: {c.review_note}
                        </small>
                        {!c.own && (
                          <div className="actions">
                            <button className="small" disabled={!!busy} onClick={() => reopen(c)}>
                              Reopen
                            </button>
                          </div>
                        )}
                      </>
                    ) : c.own ? (
                      <small>Your own clock-in: another reviewer must check it.</small>
                    ) : !c.can_decide ? (
                      <small>You rejected this before it was reopened: another reviewer must decide it.</small>
                    ) : (
                      <div className="actions">
                        <button className="primary small" disabled={!!busy} onClick={() => decide(c, 'accept')}>
                          Same person
                        </button>
                        <button className="danger small" disabled={!!busy} onClick={() => decide(c, 'reject')}>
                          Not them
                        </button>
                      </div>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}
