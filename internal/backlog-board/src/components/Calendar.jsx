import React, { useState } from 'react';
import { dateLabel, monthDays, shiftMonth, today } from '../calendar.js';
import { testsFor } from '../test-results.js';
import { appName } from '../app-assignment.js';
import { statusLabels, summaryFor, titleFor } from '../presentation.js';

export default function Calendar({ items, onOpen }) {
  const currentDay = today(), [month, setMonth] = useState(() => currentDay.slice(0, 7));
  const scheduled = items.filter(item => item.scheduledDate?.startsWith(month)).sort((a, b) => a.scheduledDate.localeCompare(b.scheduledDate) || a.priority.localeCompare(b.priority));
  const unscheduled = items.filter(item => !item.scheduledDate);
  const byDate = new Map();
  for (const item of scheduled) byDate.set(item.scheduledDate, [...(byDate.get(item.scheduledDate) || []), item]);
  const task = item => <button key={item.id} className="calendar-task" data-item-id={item.id} onClick={() => onOpen(item)}><span className={`app-dot ${item.app}`} /><span><strong>{titleFor(item)}</strong><small>{summaryFor(item)}</small><small>{appName(item.app)} · {statusLabels[item.status]}</small><small>My test results: {testsFor(item).status} · Edit</small></span></button>;
  return <section className="calendar" aria-label="Task calendar">
    <div className="calendar-heading"><div><h2>{dateLabel(`${month}-01`, { month: 'long', year: 'numeric' })}</h2><p>All-day plans · Pacific time (America/Los_Angeles)</p></div><div className="calendar-controls"><button className="button secondary" disabled={month === '1900-01'} aria-label="Previous month" onClick={() => setMonth(shiftMonth(month, -1))}>←</button><button className="button secondary" onClick={() => setMonth(currentDay.slice(0, 7))}>This month</button><button className="button secondary" disabled={month === '9999-12'} aria-label="Next month" onClick={() => setMonth(shiftMonth(month, 1))}>→</button><label>Jump to month<input type="month" min="1900-01" max="9999-12" value={month} onChange={event => { if (/^\d{4}-(0[1-9]|1[0-2])$/.test(event.target.value) && event.target.value >= '1900-01' && event.target.value <= '9999-12') setMonth(event.target.value); }} /></label></div></div>
    <p className="field-help">Open a task and choose Edit task to set, change or clear its planned date. Your filters apply here too.</p>
    <div className="calendar-scroll"><div className="calendar-grid">{['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(day => <div className="weekday" key={day}>{day}</div>)}{monthDays(month).map((day, index) => day ? <section key={day} className={`calendar-day ${day === currentDay ? 'is-today' : ''}`} aria-label={dateLabel(day)}><time dateTime={day} aria-current={day === currentDay ? 'date' : undefined}>{Number(day.slice(8))}{day === currentDay && <span>Today</span>}</time>{(byDate.get(day) || []).map(task)}</section> : <div key={`blank-${index}`} className="calendar-day blank" />)}</div></div>
    <div className="calendar-agenda"><section aria-label="Month agenda"><h3>This month · {scheduled.length}</h3>{scheduled.length ? [...byDate].map(([day, values]) => <div className="agenda-day" key={day}><h4>{dateLabel(day)}</h4>{values.map(task)}</div>) : <p className="muted">No tasks scheduled this month match your filters.</p>}</section><section aria-label="Unscheduled tasks"><h3>Unscheduled · {unscheduled.length}</h3>{unscheduled.length ? unscheduled.map(task) : <p className="muted">Every matching task has a planned date.</p>}</section></div>
  </section>;
}
