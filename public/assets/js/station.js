/*
  RFID Scan Station (public/station.html)

  Reads the Arduino Uno + RC522 over Web Serial (Chrome / Edge, localhost or HTTPS)
  and records each tapped card through the existing attendance API:

      POST api/index.php?action=attendance
      { card_uid: "A1B2C3D4", subject_id: 3 }

  The firmware prints one "CARD,<UID>" line per tap. Lines from the older serial
  attendance firmware ("UNKNOWN,<UID>" / "ATTENDANCE,<UID>,...") are accepted too.
*/
(() => {
  'use strict';

  const BAUD_RATE = 9600;
  const SAME_CARD_COOLDOWN_MS = 2500;
  const MAX_LOG_ROWS = 100;

  const state = {
    user: null,
    subjects: [],
    subjectId: null,
    port: null,
    reader: null,
    loopPromise: null,
    connected: false,
    connecting: false,
    lastUid: '',
    lastUidAt: 0,
    scanChain: Promise.resolve(),
    stats: { recorded: 0, late: 0, rejected: 0 }
  };

  function $(selector) {
    return document.querySelector(selector);
  }

  document.addEventListener('DOMContentLoaded', () => {
    initStation().catch(err => {
      console.error(err);
      setReaderBadge('Page error', 'error');
      showNotice('readerNotice', 'Could not start the station: ' + (err && err.message ? err.message : String(err)), true);
    });
  });

  async function initStation() {
    bindEvents();

    const me = await apiRequest('me');
    const user = me.user;
    if (!user || (user.role !== 'instructor' && user.role !== 'dean')) {
      location.href = (user && user.role === 'student') ? '/student/dashboard.html' : '/login.html';
      return;
    }
    state.user = user;

    document.querySelectorAll('[data-station-role]').forEach(node => {
      node.textContent = user.role === 'dean' ? 'Dean / Administrator' : 'Instructor';
    });
    const back = $('#backLink');
    if (back) back.href = user.role === 'dean' ? '/dean/subjects.html' : '/instructor/subjects.html';

    if (!('serial' in navigator)) {
      const hint = $('#serialHint');
      if (hint) {
        hint.textContent = 'This browser does not support Web Serial. Open this page in Google Chrome or Microsoft Edge on the computer where the Arduino is plugged in (address must be localhost or HTTPS).';
        hint.classList.add('hint-error');
      }
      setReaderBadge('Browser not supported', 'error');
    }

    await loadSubjects();
    updateConnectAvailability();
    updateLiveSubtitle();
  }

  function bindEvents() {
    const subjectSelect = $('#subjectSelect');
    if (subjectSelect) subjectSelect.addEventListener('change', onSubjectChange);

    const reload = $('#reloadSubjects');
    if (reload) reload.addEventListener('click', () => { loadSubjects(); });

    const connectBtn = $('#connectBtn');
    if (connectBtn) connectBtn.addEventListener('click', connectReader);

    const disconnectBtn = $('#disconnectBtn');
    if (disconnectBtn) disconnectBtn.addEventListener('click', disconnectReader);
  }

  /* ------------------------------------------------------------------ */
  /* Subjects                                                           */
  /* ------------------------------------------------------------------ */

  async function loadSubjects() {
    const select = $('#subjectSelect');
    if (!select) return;

    const keep = select.value || (state.subjectId ? String(state.subjectId) : '');
    select.disabled = true;
    select.innerHTML = '<option value="">Loading subjects...</option>';
    hideNotice('subjectNotice');

    try {
      const data = await apiRequest('subjects');
      const subjects = Array.isArray(data.subjects) ? data.subjects : [];
      state.subjects = subjects;

      if (!subjects.length) {
        select.innerHTML = '<option value="">No subjects available</option>';
        state.subjectId = null;
        const isDean = state.user && state.user.role === 'dean';
        showNotice(
          'subjectNotice',
          isDean
            ? 'There are no subjects yet. Create one below on the Dean -> Subjects page (with an instructor assigned) first.'
            : 'You have no subjects yet. Add one on the Subject page first (Add Subject), then come back here.',
          true
        );
        updateSubjectMeta();
        updateLiveSubtitle();
        updateConnectAvailability();
        return;
      }

      select.innerHTML = '<option value="">Select subject...</option>';
      subjects.forEach(subject => {
        const option = document.createElement('option');
        option.value = String(subject.id);
        const parts = [subject.subject_code || ('Subject #' + subject.id), subject.subject_name || ''].filter(Boolean);
        let label = parts.join(' - ');
        if (subject.schedule) label += ' (' + subject.schedule + ')';
        option.textContent = label;
        select.appendChild(option);
      });

      select.disabled = false;
      if (keep && subjects.some(subject => String(subject.id) === keep)) {
        select.value = keep;
      }
      onSubjectChange();
    } catch (err) {
      select.innerHTML = '<option value="">Could not load subjects</option>';
      showNotice('subjectNotice', 'Could not load subjects: ' + (err && err.message ? err.message : 'request failed.'), true);
    }

    updateConnectAvailability();
  }

  function currentSubject() {
    if (!state.subjectId) return null;
    return state.subjects.find(subject => Number(subject.id) === Number(state.subjectId)) || null;
  }

  function onSubjectChange() {
    const select = $('#subjectSelect');
    const value = select ? select.value : '';
    state.subjectId = value ? Number(value) : null;
    updateSubjectMeta();
    updateLiveSubtitle();
    updateConnectAvailability();
  }

  function updateSubjectMeta() {
    const meta = $('#subjectMeta');
    if (!meta) return;
    const subject = currentSubject();
    if (!subject) {
      meta.textContent = 'Select a subject to see its schedule, room and grace period.';
      meta.classList.remove('meta-warn');
      return;
    }
    const parts = [];
    if (subject.schedule) parts.push('Schedule: ' + subject.schedule);
    if (subject.start_time) {
      let time = 'Starts ' + subject.start_time;
      if (subject.end_time) time += ' - ' + subject.end_time;
      parts.push(time);
    }
    const grace = (subject.grace_minutes === null || subject.grace_minutes === undefined) ? 15 : subject.grace_minutes;
    parts.push('Grace period: ' + grace + ' min');
    if (subject.room) parts.push('Room: ' + subject.room);
    if (subject.instructor_name) parts.push('Instructor: ' + subject.instructor_name);
    meta.textContent = parts.join('  |  ');
    if (!subject.start_time) {
      meta.classList.add('meta-warn');
      meta.textContent += '  |  No start time set: scans will be marked PRESENT.';
    } else {
      meta.classList.remove('meta-warn');
    }
  }

  function updateLiveSubtitle() {
    const node = $('#liveSubtitle');
    if (!node) return;
    const subject = currentSubject();
    if (!state.connected) {
      node.textContent = subject
        ? 'Reader not connected. Connect it above; cards will be recorded for ' + subject.subject_code + '.'
        : 'Select a subject and connect the reader to start.';
      return;
    }
    node.textContent = subject
      ? 'Connected - tap a card on the reader. Recording for ' + subject.subject_code + ' - ' + subject.subject_name + '.'
      : 'Connected, but no subject is selected. Choose a subject above before tapping cards.';
  }

  function updateConnectAvailability() {
    const btn = $('#connectBtn');
    if (!btn) return;
    if (!('serial' in navigator)) {
      btn.disabled = true;
      btn.title = 'Web Serial is not supported in this browser';
      return;
    }
    if (state.connected || state.connecting) {
      btn.disabled = true;
      return;
    }
    if (!state.subjectId) {
      btn.disabled = true;
      btn.title = 'Select a subject first';
      return;
    }
    btn.disabled = false;
    btn.title = '';
  }

  /* ------------------------------------------------------------------ */
  /* Web Serial connection                                              */
  /* ------------------------------------------------------------------ */

  async function connectReader() {
    if (!('serial' in navigator) || state.connected || state.connecting) return;
    if (!state.subjectId) {
      showNotice('readerNotice', 'Choose a subject in step 1 first, then connect the reader.', true);
      return;
    }
    if (typeof navigator.serial.requestPort !== 'function') {
      setReaderBadge('Web Serial unavailable', 'error');
      return;
    }

    state.connecting = true;
    updateConnectAvailability();
    hideNotice('readerNotice');
    setReaderBadge('Choose the Arduino port...', 'warn');
    const connectBtn = $('#connectBtn');
    if (connectBtn) connectBtn.textContent = 'Waiting for port...';

    try {
      const port = await navigator.serial.requestPort();
      setReaderBadge('Opening port...', 'warn');
      await port.open({ baudRate: BAUD_RATE });

      const decoder = new TextDecoderStream();
      const pipePromise = port.readable.pipeTo(decoder.writable).catch(() => {});
      const reader = decoder.readable.getReader();

      state.port = port;
      state.reader = reader;
      state.connected = true;
      state.connecting = false;

      setReaderBadge('Connected', 'ok');
      const disconnectBtn = $('#disconnectBtn');
      if (disconnectBtn) disconnectBtn.hidden = false;
      if (connectBtn) connectBtn.textContent = 'Reader connected';
      updateLiveSubtitle();
      updateConnectAvailability();
      setLastScan('idle', 'Reader connected - tap a card', 'Recording for ' + (currentSubject() ? currentSubject().subject_code : 'no subject') + '.');

      state.loopPromise = readLoop(port, reader, pipePromise);
    } catch (err) {
      state.connecting = false;
      state.connected = false;
      state.port = null;
      state.reader = null;
      if (connectBtn) connectBtn.textContent = 'Connect reader (USB serial)';

      if (err && (err.name === 'NotFoundError' || /no port selected/i.test(String(err.message || '')))) {
        setReaderBadge('No port selected', 'idle');
      } else {
        setReaderBadge('Could not open port', 'error');
        showNotice(
          'readerNotice',
          'Could not open the serial port: ' + (err && err.message ? err.message : 'unknown error') +
          '. Close the Arduino Serial Monitor (or any other program using the COM port) and try again.',
          true
        );
      }
      updateConnectAvailability();
    }
  }

  async function readLoop(port, reader, pipePromise) {
    let buffer = '';
    try {
      while (true) {
        const { value, done } = await reader.read();
        if (done) break;
        if (!value) continue;
        buffer += value;
        let newlineIndex;
        while ((newlineIndex = buffer.indexOf('\n')) >= 0) {
          const line = buffer.slice(0, newlineIndex).replace(/\r$/, '');
          buffer = buffer.slice(newlineIndex + 1);
          handleSerialLine(line);
        }
        if (buffer.length > 400) buffer = '';
      }
    } catch (err) {
      // Port unplugged or stream error.
    } finally {
      try { reader.releaseLock(); } catch (_) {}
      try { await pipePromise; } catch (_) {}
      if (state.port === port) {
        // Unexpected disconnect: cable unplugged, board reset, etc.
        state.port = null;
        state.connected = false;
        state.reader = null;
        state.loopPromise = null;
        try { await port.close(); } catch (_) {}
        handleDisconnected('Reader disconnected', 'warn');
        showNotice('readerNotice', 'The reader was disconnected. Plug the Arduino back in and press "Connect reader (USB serial)" again.', true);
      }
    }
  }

  async function disconnectReader() {
    const port = state.port;
    const reader = state.reader;
    const loop = state.loopPromise;

    state.port = null;
    state.connected = false;
    state.reader = null;
    state.loopPromise = null;

    if (reader) { try { await reader.cancel(); } catch (_) {} }
    if (loop) { try { await loop; } catch (_) {} }
    if (port) { try { await port.close(); } catch (_) {} }

    handleDisconnected('Disconnected', 'idle');
    hideNotice('readerNotice');
  }

  function handleDisconnected(badgeText, tone) {
    setReaderBadge(badgeText, tone);
    const disconnectBtn = $('#disconnectBtn');
    if (disconnectBtn) disconnectBtn.hidden = true;
    const connectBtn = $('#connectBtn');
    if (connectBtn) connectBtn.textContent = 'Connect reader (USB serial)';
    setLastScan('idle', 'Waiting for a card...', 'Connect the reader to start scanning.');
    updateLiveSubtitle();
    updateConnectAvailability();
  }

  /* ------------------------------------------------------------------ */
  /* Serial line parsing -> attendance API                              */
  /* ------------------------------------------------------------------ */

  function handleSerialLine(rawLine) {
    const line = String(rawLine || '').trim();
    if (!line) return;

    // Current firmware: "CARD,A1B2C3D4"
    let match = /^CARD[,:]\s*([0-9A-Fa-f]{2,32})$/.exec(line);
    // Older serial attendance firmware output, accepted for compatibility
    if (!match) match = /^(?:UNKNOWN|ATTENDANCE),([0-9A-Fa-f]{2,32})\b/.exec(line);
    if (!match) return;

    const uid = match[1].toUpperCase();
    const now = Date.now();
    if (uid === state.lastUid && (now - state.lastUidAt) < SAME_CARD_COOLDOWN_MS) return;
    state.lastUid = uid;
    state.lastUidAt = now;

    state.scanChain = state.scanChain
      .then(() => processScan(uid))
      .catch(err => console.error('Scan handling error', err));
  }

  async function processScan(uid) {
    const subject = currentSubject();
    const subjectId = state.subjectId;

    if (!subjectId) {
      state.stats.rejected++;
      updateStats();
      addLogRow({
        uid, student: '-', subject: '-', result: 'rejected', resultText: 'NO SUBJECT',
        note: 'Select a subject first, then tap the card again.', time: formatNow()
      });
      setLastScan('error', 'No subject selected', 'Choose the class in step 1, then tap the card again. (' + uid + ')');
      return;
    }

    const subjectLabel = subject ? subject.subject_code : ('#' + subjectId);
    setLastScan('busy', 'Recording ' + uid + '...', 'Sending the card to the server...');

    try {
      const data = await apiRequest('attendance', {
        method: 'POST',
        body: { card_uid: uid, subject_id: subjectId }
      });

      const status = String(data.status || 'present').toLowerCase();
      const isLate = status === 'late';
      const already = !!data.already_recorded;

      if (!already) {
        state.stats.recorded++;
        if (isLate) state.stats.late++;
      }
      updateStats();

      const time = data.time_in ? String(data.time_in).slice(0, 8) : formatNow();
      const savedSubject = data.subject_code || subjectLabel;
      const displayName = (data.student_name || 'Student') + (data.student_number ? ' (' + data.student_number + ')' : '');
      const resultText = isLate ? 'LATE' : 'PRESENT';
      const note = already
        ? 'Already recorded today at ' + time + ' - the first scan is kept.'
        : 'Saved for ' + savedSubject + ' at ' + time;

      addLogRow({
        uid, student: displayName, subject: savedSubject,
        result: isLate ? 'late' : 'present', resultText, note, time
      });
      setLastScan(
        isLate ? 'warn' : 'ok',
        (data.student_name || 'Student') + ' - ' + resultText,
        savedSubject + ' at ' + time + (already ? ' (already recorded earlier today)' : ' - attendance saved')
      );
    } catch (err) {
      state.stats.rejected++;
      updateStats();
      const message = (err && err.message) ? err.message : 'Request failed.';
      let resultText = 'NOT ACCEPTED';
      if (/unknown rfid/i.test(message)) resultText = 'UNKNOWN CARD';
      else if (/not enrolled/i.test(message)) resultText = 'NOT ENROLLED';
      else if (/not assigned/i.test(message)) resultText = 'WRONG SUBJECT';
      else if (/subject not found/i.test(message)) resultText = 'NO SUBJECT';

      addLogRow({
        uid, student: '-', subject: subjectLabel, result: 'rejected', resultText,
        note: message, time: formatNow()
      });
      setLastScan('error', resultText + ' - ' + uid, message);
    }
  }

  /* ------------------------------------------------------------------ */
  /* UI helpers                                                         */
  /* ------------------------------------------------------------------ */

  function formatNow() {
    const d = new Date();
    const pad = n => String(n).padStart(2, '0');
    return pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
  }

  function addLogRow(entry) {
    const tbody = $('#scanLog');
    if (!tbody) return;

    const empty = tbody.querySelector('.empty-row');
    if (empty && empty.parentElement) empty.parentElement.remove();

    const row = document.createElement('tr');

    const tdTime = document.createElement('td');
    tdTime.textContent = entry.time || formatNow();
    row.appendChild(tdTime);

    const tdUid = document.createElement('td');
    tdUid.className = 'uid';
    tdUid.textContent = entry.uid;
    row.appendChild(tdUid);

    const tdStudent = document.createElement('td');
    tdStudent.textContent = entry.student || '-';
    row.appendChild(tdStudent);

    const tdSubject = document.createElement('td');
    tdSubject.textContent = entry.subject || '-';
    row.appendChild(tdSubject);

    const tdResult = document.createElement('td');
    const pill = document.createElement('span');
    pill.className = 'pill pill-' + entry.result;
    pill.textContent = entry.resultText;
    tdResult.appendChild(pill);
    row.appendChild(tdResult);

    const tdNote = document.createElement('td');
    tdNote.textContent = entry.note || '';
    row.appendChild(tdNote);

    tbody.insertBefore(row, tbody.firstChild);
    while (tbody.rows.length > MAX_LOG_ROWS) {
      tbody.deleteRow(tbody.rows.length - 1);
    }
  }

  function setLastScan(tone, title, detail) {
    const box = $('#lastScan');
    if (box) box.dataset.tone = tone;
    const titleNode = $('#lastScanTitle');
    if (titleNode) titleNode.textContent = title;
    const detailNode = $('#lastScanDetail');
    if (detailNode) detailNode.textContent = detail;
  }

  function updateStats() {
    const recorded = $('#statRecorded');
    if (recorded) recorded.textContent = String(state.stats.recorded);
    const late = $('#statLate');
    if (late) late.textContent = String(state.stats.late);
    const rejected = $('#statRejected');
    if (rejected) rejected.textContent = String(state.stats.rejected);
  }

  function setReaderBadge(text, tone) {
    const badge = $('#readerBadge');
    if (!badge) return;
    badge.textContent = text;
    badge.dataset.tone = tone || 'idle';
  }

  function showNotice(id, message, isError) {
    const node = document.getElementById(id);
    if (!node) return;
    node.hidden = false;
    node.textContent = message;
    node.classList.toggle('notice-error', !!isError);
  }

  function hideNotice(id) {
    const node = document.getElementById(id);
    if (!node) return;
    node.hidden = true;
    node.textContent = '';
  }
})();
