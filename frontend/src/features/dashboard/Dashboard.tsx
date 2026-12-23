import { useState, useEffect } from 'react'
import type { FormEvent } from 'react'
import { useNavigate } from 'react-router-dom'
import { CalendarDays, ChevronRight, Plus, RotateCcw } from 'lucide-react'
import { getTracks, createTrack } from '../../api/tracks.ts'
import type { TrackItem } from '../../api/tracks.ts'
import { getTrackCalendar } from '../../api/dailyLogs.ts'
import type { CalendarDayItem } from '../../api/dailyLogs.ts'
import { StreakBuddiesModal, StreakBuddiesButton } from '../../components/common/StreakBuddiesModal.tsx'
import { useAuth } from '../../context/AuthContext.tsx'
import type { ApiError } from '../../api/client.ts'
import {
  formatYmd,
  calculateEndDate,
  getTomorrowInTimezone,
  formatTrackStatus,
  getGreeting,
  getTodayInTimezone,
  getDayOfWeekFromYmd,
  addDaysToYmd,
} from '../../utils/date.ts'

interface CreateTrackModalProps {
  onClose: () => void
  onSuccess: (newTrack: TrackItem) => void
  userTimezone?: string
}

export function CreateTrackModal({ onClose, onSuccess, userTimezone }: CreateTrackModalProps) {
  const minStartDate = getTomorrowInTimezone(userTimezone)
  const [name, setName] = useState('')
  const [description, setDescription] = useState('')
  const [startDate, setStartDate] = useState(minStartDate)
  const [duration, setDuration] = useState(30)
  const [submitting, setSubmitting] = useState(false)
  const [generalError, setGeneralError] = useState('')
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({})

  const calculatedEndDate = calculateEndDate(startDate, duration)

  const handleSubmit = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    setGeneralError('')
    setFieldErrors({})

    if (!name.trim()) {
      setFieldErrors({ name: ['Track name is required.'] })
      return
    }

    if (!startDate || startDate < minStartDate) {
      setFieldErrors({ start_date: [`Start date must be tomorrow (${formatYmd(minStartDate)}) or later.`] })
      return
    }

    if (!duration || duration < 1) {
      setFieldErrors({ duration_days: ['Duration must be at least 1 day.'] })
      return
    }

    setSubmitting(true)
    try {
      const created = await createTrack({
        name: name.trim(),
        description: description.trim() || null,
        start_date: startDate,
        duration_days: duration,
      })
      onSuccess(created)
      onClose()
    } catch (err: unknown) {
      const apiErr = err as ApiError
      setGeneralError(apiErr.message || 'Failed to create track. Please check your inputs.')
      if (apiErr.errors) {
        setFieldErrors(apiErr.errors)
      }
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="modal-backdrop" onMouseDown={onClose}>
      <div className="modal" onMouseDown={(e) => e.stopPropagation()}>
        <div className="modal-head">
          <div>
            <span className="eyebrow">NEW TRACK</span>
            <h2>Create a Track</h2>
          </div>
          <button type="button" className="icon-button" onClick={onClose} aria-label="Close modal">
            ×
          </button>
        </div>

        {generalError && (
          <div className="auth-alert" role="alert" style={{ margin: '16px 20px 0' }}>
            <strong>{generalError}</strong>
          </div>
        )}

        <form onSubmit={handleSubmit} noValidate style={{ padding: '20px' }}>
          <label>
            Track name
            <input
              type="text"
              placeholder="e.g. Daily Coding Habit"
              value={name}
              onChange={(e) => setName(e.target.value)}
              required
            />
          </label>
          {fieldErrors.name && (
            <small className="field-error" style={{ color: 'var(--status-missed)', display: 'block', marginTop: '-8px', marginBottom: '12px' }}>
              {fieldErrors.name[0]}
            </small>
          )}

          <label>
            Description (optional)
            <textarea
              placeholder="What consistency or practice are you building?"
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              rows={3}
            />
          </label>
          {fieldErrors.description && (
            <small className="field-error" style={{ color: 'var(--status-missed)', display: 'block', marginTop: '-8px', marginBottom: '12px' }}>
              {fieldErrors.description[0]}
            </small>
          )}

          <div className="form-grid">
            <label>
              Start date
              <input
                type="date"
                min={minStartDate}
                value={startDate}
                onChange={(e) => setStartDate(e.target.value)}
                required
              />
            </label>
            <label>
              Duration (days)
              <input
                type="number"
                min="1"
                value={duration}
                onChange={(e) => setDuration(Math.max(1, parseInt(e.target.value, 10) || 1))}
                required
              />
            </label>
          </div>

          {fieldErrors.start_date && (
            <small className="field-error" style={{ color: 'var(--status-missed)', display: 'block', marginTop: '-8px', marginBottom: '12px' }}>
              {fieldErrors.start_date[0]}
            </small>
          )}
          {fieldErrors.duration_days && (
            <small className="field-error" style={{ color: 'var(--status-missed)', display: 'block', marginTop: '-8px', marginBottom: '12px' }}>
              {fieldErrors.duration_days[0]}
            </small>
          )}

          <small
            className="helper-text"
            style={{ color: 'var(--muted)', display: 'block', margin: '4px 0 16px', fontSize: '12px' }}
          >
            A track starts the day after it is created, so its activities can be set up first.
          </small>

          <div className="end-date" style={{ marginBottom: '20px' }}>
            <CalendarDays size={16} />
            <span>Calculated end date:</span>
            <strong>{formatYmd(calculatedEndDate)}</strong>
          </div>

          <div className="modal-actions">
            <button type="button" className="button secondary" onClick={onClose} disabled={submitting}>
              Cancel
            </button>
            <button type="submit" className="button primary" disabled={submitting}>
              {submitting ? 'Creating...' : 'Create Track'}
            </button>
          </div>
        </form>
      </div>
    </div>
  )
}

export function Dashboard() {
  const navigate = useNavigate()
  const { user } = useAuth()
  const [tracks, setTracks] = useState<TrackItem[]>([])
  const [calendarDays, setCalendarDays] = useState<CalendarDayItem[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [modalOpen, setModalOpen] = useState(false)
  const [streakBuddiesOpen, setStreakBuddiesOpen] = useState(false)
  const [trackTab, setTrackTab] = useState<'active' | 'expired'>('active')

  const loadTrackCalendar = (trackList: TrackItem[]) => {
    const active = trackList.find((t) => t.status === 'active') || (trackList.length > 0 ? trackList[0] : null)
    if (active) {
      getTrackCalendar(active.id)
        .then((res) => setCalendarDays(res.days || []))
        .catch(() => setCalendarDays([]))
    } else {
      setCalendarDays([])
    }
  }

  const fetchTracks = () => {
    setLoading(true)
    setError(null)
    getTracks(true)
      .then((data) => {
        setTracks(data)
        loadTrackCalendar(data)
        setLoading(false)
      })
      .catch((err: unknown) => {
        const apiErr = err as ApiError
        setError(apiErr.message || 'Failed to load tracks. Please try again.')
        setLoading(false)
      })
  }

  useEffect(() => {
    let ignore = false
    getTracks(true)
      .then((data) => {
        if (!ignore) {
          setTracks(data)
          loadTrackCalendar(data)
          setLoading(false)
        }
      })
      .catch((err: unknown) => {
        if (!ignore) {
          const apiErr = err as ApiError
          setError(apiErr.message || 'Failed to load tracks. Please try again.')
          setLoading(false)
        }
      })

    return () => {
      ignore = true
    }
  }, [])

  const handleCreateSuccess = () => {
    fetchTracks()
  }

  const userDisplayName = user?.name || 'there'
  const activeCount = tracks.filter((t) => t.status === 'active').length
  const activeOrUpcomingTracks = tracks.filter((t) => t.status !== 'expired')
  const expiredTracks = tracks.filter((t) => t.status === 'expired')
  const visibleTracks = trackTab === 'active' ? activeOrUpcomingTracks : expiredTracks
  const activeTrack = tracks.find((t) => t.status === 'active') || (activeOrUpcomingTracks.length > 0 ? activeOrUpcomingTracks[0] : null)
  const greeting = getGreeting(user?.timezone)
  const today = getTodayInTimezone(user?.timezone)

  // Calculate Monday through Sunday of the current week in user timezone
  const dayOfWeek = getDayOfWeekFromYmd(today) // 0 = Sun, 1 = Mon, ..., 6 = Sat
  const mondayOffset = dayOfWeek === 0 ? -6 : 1 - dayOfWeek
  const mondayYmd = addDaysToYmd(today, mondayOffset)

  const weekDays = ['M', 'T', 'W', 'T', 'F', 'S', 'S'].map((label, index) => {
    const dateStr = addDaysToYmd(mondayYmd, index)
    const isToday = dateStr === today
    const dayData = calendarDays.find((d) => d.date === dateStr)
    const isDone = dayData ? dayData.day_status === 'completed' || dayData.completion_percentage >= 100 : false
    return {
      label,
      dateStr,
      isToday,
      isDone,
      dayStatus: dayData?.day_status,
      pct: dayData ? Math.round(dayData.completion_percentage) : 0,
    }
  })

  return (
    <div className="page">
      <header className="page-header">
        <div>
          <p className="eyebrow">YOUR WORKSPACE</p>
          <h1>{greeting}, {userDisplayName}</h1>
        </div>
        <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' }}>
          <StreakBuddiesButton onClick={() => setStreakBuddiesOpen(true)} />
          <button className="button primary" onClick={() => setModalOpen(true)}>
            <Plus size={18} />
            Create Track
          </button>
        </div>
      </header>

      <section>
        <div className="section-heading" style={{ flexWrap: 'wrap', gap: '10px' }}>
          <div>
            <h2>My Tracks</h2>
            <p>
              {activeCount} active track{activeCount === 1 ? '' : 's'} (of {tracks.length} total)
            </p>
          </div>
          {tracks.length > 0 && (
            <div className="plans-filters" role="tablist" aria-label="Track status filter">
              <button
                type="button"
                role="tab"
                aria-selected={trackTab === 'active'}
                className={`plans-filter-pill ${trackTab === 'active' ? 'active' : ''}`}
                onClick={() => setTrackTab('active')}
              >
                <span>Active</span>
                <span style={{ opacity: 0.75, fontSize: '11px' }}>{activeOrUpcomingTracks.length}</span>
              </button>
              <button
                type="button"
                role="tab"
                aria-selected={trackTab === 'expired'}
                className={`plans-filter-pill ${trackTab === 'expired' ? 'active' : ''}`}
                onClick={() => setTrackTab('expired')}
              >
                <span>Expired</span>
                <span style={{ opacity: 0.75, fontSize: '11px' }}>{expiredTracks.length}</span>
              </button>
            </div>
          )}
        </div>

        {loading ? (
          <div className="panel" style={{ textAlign: 'center', padding: '48px 20px' }}>
            <div
              style={{
                width: '32px',
                height: '32px',
                border: '3px solid var(--border)',
                borderTopColor: 'var(--accent)',
                borderRadius: '50%',
                animation: 'spin 0.8s linear infinite',
                margin: '0 auto 12px',
              }}
            />
            <p className="muted" style={{ margin: 0, fontSize: '14px' }}>
              Loading tracks...
            </p>
          </div>
        ) : error ? (
          <div className="panel" style={{ textAlign: 'center', padding: '36px 20px' }}>
            <p style={{ color: 'var(--status-missed)', marginBottom: '16px', fontSize: '14px' }}>{error}</p>
            <button className="button secondary" onClick={fetchTracks}>
              <RotateCcw size={16} /> Retry
            </button>
          </div>
        ) : tracks.length === 0 ? (
          <button className="empty-track" onClick={() => setModalOpen(true)}>
            <span>
              <Plus size={24} />
            </span>
            <strong>No tracks yet</strong>
            <small>Click to create your first track</small>
          </button>
        ) : visibleTracks.length === 0 ? (
          <div className="panel" style={{ textAlign: 'center', padding: '28px 18px' }}>
            <p className="muted" style={{ margin: trackTab === 'active' ? '0 0 14px' : 0, fontSize: '13.5px' }}>
              {trackTab === 'active'
                ? 'No active or upcoming tracks right now.'
                : 'No expired tracks yet.'}
            </p>
            {trackTab === 'active' && (
              <button type="button" className="button primary" onClick={() => setModalOpen(true)}>
                <Plus size={16} /> Create Track
              </button>
            )}
          </div>
        ) : (
          <div className="track-grid">
            {visibleTracks.map((track) => {
              const statusColor =
                track.status === 'active'
                  ? 'var(--status-completed)'
                  : track.status === 'upcoming'
                  ? 'var(--status-partial)'
                  : 'var(--status-upcoming)'

              const overallPct = track.progress ? Math.round(track.progress.overall_percentage) : 0
              const completedDays = track.progress ? track.progress.completed_days : 0
              const totalDays = track.progress ? track.progress.total_days : track.duration_days
              const todayProgress = track.progress?.today

              return (
                <article
                  className="track-card"
                  key={track.id}
                  onClick={() => navigate(`/tracks/${track.id}`)}
                  style={{ cursor: 'pointer', padding: '14px 16px' }}
                >
                  <div
                    style={{
                      display: 'flex',
                      alignItems: 'center',
                      justifyContent: 'space-between',
                      gap: '10px',
                      marginBottom: '10px',
                    }}
                  >
                    <h3
                      style={{
                        margin: 0,
                        fontSize: '16px',
                        overflow: 'hidden',
                        textOverflow: 'ellipsis',
                        whiteSpace: 'nowrap',
                        minWidth: 0,
                      }}
                    >
                      {track.name}
                    </h3>

                    <div style={{ display: 'inline-flex', alignItems: 'center', gap: '8px', flexShrink: 0 }}>
                      <span className="status" style={{ color: statusColor }}>
                        <i
                          style={{
                            width: '7px',
                            height: '7px',
                            borderRadius: '50%',
                            display: 'inline-block',
                            background: statusColor,
                          }}
                        />
                        {formatTrackStatus(track.status, track.start_date)}
                      </span>
                      <ChevronRight size={16} style={{ color: 'var(--muted)' }} />
                    </div>
                  </div>

                  <div className="progress-track">
                    <span style={{ width: `${Math.min(100, Math.max(0, overallPct))}%` }} />
                  </div>

                  <div
                    style={{
                      marginTop: '9px',
                      fontSize: '12px',
                      color: 'var(--muted)',
                      display: 'flex',
                      justifyContent: 'space-between',
                      alignItems: 'center',
                      gap: '8px',
                    }}
                  >
                    <span>
                      <strong style={{ color: 'var(--text)' }}>{overallPct}%</strong> · {completedDays}/{totalDays} days
                    </span>
                    {todayProgress ? (
                      <span>
                        Today: <strong style={{ color: 'var(--text)' }}>{todayProgress.day_status}</strong>
                      </span>
                    ) : track.status === 'upcoming' ? (
                      <span>{track.duration_days} days</span>
                    ) : (
                      <span>Ended</span>
                    )}
                  </div>
                </article>
              )
            })}
          </div>
        )}
      </section>

      {/* Recent activity & Weekly status */}
      <section className="bottom-grid">
        <div className="panel">
          <div className="section-heading">
            <div>
              <h2>Recent activity</h2>
              <p>Your latest updates</p>
            </div>
          </div>
          {activeTrack ? (
            <div style={{ display: 'flex', flexDirection: 'column', gap: '8px', fontSize: '13px', marginTop: '12px' }}>
              <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
                <span className="muted">Active track:</span>
                <strong style={{ color: 'var(--text)' }}>{activeTrack.name}</strong>
              </div>
              <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
                <span className="muted">Overall progress:</span>
                <strong style={{ color: 'var(--accent)' }}>
                  {activeTrack.progress ? Math.round(activeTrack.progress.overall_percentage) : 0}%
                </strong>
              </div>
              <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
                <span className="muted">Today&apos;s status:</span>
                <strong style={{ color: 'var(--text)' }}>
                  {activeTrack.progress?.today ? activeTrack.progress.today.day_status : 'Awaiting log'}
                </strong>
              </div>
            </div>
          ) : (
            <p className="muted">No recent activity recorded yet.</p>
          )}
        </div>
        <div className="panel summary-panel">
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: '4px' }}>
            <h2 style={{ margin: 0 }}>This week</h2>
            {activeTrack && (
              <span style={{ fontSize: '12px', color: 'var(--muted)' }}>
                {activeTrack.name}
              </span>
            )}
          </div>
          <div className="week-days">
            {weekDays.map((d, i) => (
              <div
                key={i}
                className={`${d.isDone ? 'done' : ''} ${d.isToday ? 'today' : ''}`}
                title={`${formatYmd(d.dateStr, { weekday: 'short', month: 'short', day: 'numeric' })}: ${
                  d.isDone ? 'Completed (100%)' : d.dayStatus ? `${d.dayStatus} (${d.pct}%)` : 'No logs'
                }`}
              >
                <span>{d.label}</span>
                <i>{d.isDone ? '✓' : d.isToday ? '•' : ''}</i>
              </div>
            ))}
          </div>
        </div>
      </section>

      {modalOpen && (
        <CreateTrackModal
          onClose={() => setModalOpen(false)}
          onSuccess={handleCreateSuccess}
          userTimezone={user?.timezone}
        />
      )}

      <StreakBuddiesModal
        isOpen={streakBuddiesOpen}
        onClose={() => setStreakBuddiesOpen(false)}
      />
    </div>
  )
}
