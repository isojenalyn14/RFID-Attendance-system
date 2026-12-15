document.addEventListener('DOMContentLoaded', async () => {
  if (!document.body.hasAttribute('data-protected')) return;
  const page = location.pathname.split('/').pop();
  const $ = (selector, root=document) => root.querySelector(selector);
  const $$ = (selector, root=document) => [...root.querySelectorAll(selector)];
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  let preferredDateFormat='MMM DD, YYYY';
  const dateText = value => {
    if (!value) return '—';
    const d = new Date(`${value}T00:00:00`);
    if (Number.isNaN(d.getTime())) return value;
    if (preferredDateFormat==='DD/MM/YYYY') return d.toLocaleDateString('en-GB');
    if (preferredDateFormat==='MM/DD/YYYY') return d.toLocaleDateString('en-US');
    return d.toLocaleDateString('en-US',{year:'numeric',month:'short',day:'2-digit'});
  };
  const timeText = value => {
    if (!value) return '—';
    const parts=String(value).split(':');
    if(parts.length<2) return value;
    const d=new Date(); d.setHours(+parts[0],+parts[1],0,0);
    return d.toLocaleTimeString([],{hour:'numeric',minute:'2-digit'});
  };
  const set = (selector, value) => $$(selector).forEach(node => node.textContent = value ?? '0');
  const statusPill = status => {
    const key=String(status||'').toLowerCase();
    const cls=({active:'active-status',recorded:'completed',alert:'status-alert'})[key]||key;
    return `<span class="status ${esc(cls)}">${esc(status||'—')}</span>`;
  };
  const formMessage = (form,msg,error=false) => {
    let p=$('[data-system-message]',form);
    if(!p){p=document.createElement('p');p.dataset.systemMessage='';p.setAttribute('role','status');form.appendChild(p);}
    p.textContent=msg;p.style.color=error?'#b42318':'#16803c';
  };

  try {
    const me=await apiRequest('me');
    const user=me.user;
    set('[data-user-name]',user.full_name);
    set('[data-profile-name]',user.full_name);
    set('[data-user-email]',user.email);
    set('[data-user-program]',user.program||user.department||'');
    set('[data-profile-program]',user.program||user.department||'');
    set('[data-user-id]',user.student_id||user.employee_id||'');
    const initials=(user.full_name||'').trim().split(/\s+/).slice(0,2).map(x=>x[0]||'').join('').toUpperCase();
    set('[data-user-initials]',initials);
    set('[data-current-date]',new Date().toLocaleDateString(undefined,{year:'numeric',month:'long',day:'numeric'}));

    $$('[data-profile-full-name]').forEach(n=>n.value=user.full_name||'');
    $$('[data-profile-email]').forEach(n=>n.value=user.email||'');
    $$('[data-profile-department]').forEach(n=>n.value=user.department||'');
    $$('[data-profile-program]').forEach(n=>n.value=user.program||'');
    $$('[data-profile-student-id]').forEach(n=>n.value=user.student_id||'');
    $$('[data-profile-username]').forEach(n=>n.value=user.username||'');

    if(user.role==='dean'){
      let currentPrefs={date_format:'MMM DD, YYYY',notification_preference:'Show attendance alerts'};
      try { const prefs=await apiRequest('preferences'); currentPrefs=prefs.preferences||currentPrefs; } catch (_) {}
      preferredDateFormat=currentPrefs.date_format||preferredDateFormat;
      const df=$('[data-date-format]'),np=$('[data-notification-preference]');
      if(df)df.value=currentPrefs.date_format||preferredDateFormat;
      if(np)np.value=currentPrefs.notification_preference||'Show attendance alerts';
      const prefsForm=$('[data-preferences-form]');
      if(prefsForm)prefsForm.addEventListener('submit',async e=>{
        e.preventDefault();const fd=new FormData(prefsForm);
        try{const saved=await apiRequest('preferences',{method:'POST',body:Object.fromEntries(fd.entries())});preferredDateFormat=fd.get('date_format');formMessage(prefsForm,saved.message);}
        catch(err){formMessage(prefsForm,err.message,true);}
      });
    }

    const profileForm=$('[data-profile-form]');
    if(profileForm) profileForm.addEventListener('submit',async e=>{
      e.preventDefault(); const fd=new FormData(profileForm);
      try {
        const result=await apiRequest('profile',{method:'POST',body:Object.fromEntries(fd.entries())});
        formMessage(profileForm,result.message);
        set('[data-profile-name]',result.user.full_name);
      } catch(err){formMessage(profileForm,err.message,true);}
    });
    const passwordForm=$('[data-password-form]');
    if(passwordForm) passwordForm.addEventListener('submit',async e=>{
      e.preventDefault();const fd=new FormData(passwordForm);
      try {const result=await apiRequest('change-password',{method:'POST',body:Object.fromEntries(fd.entries())});formMessage(passwordForm,result.message);passwordForm.reset();}
      catch(err){formMessage(passwordForm,err.message,true);}
    });

    
    const subjectsResult=await apiRequest('subjects');
    const subjects=subjectsResult.subjects||[];
    $$('[data-subject-picker]').forEach(select=>{
      const old=select.value;
      select.innerHTML='<option value="">Select subject</option>'+subjects.map(s=>`<option value="${s.id}">${esc(s.subject_code)} — ${esc(s.subject_name)}</option>`).join('');
      if(old)select.value=old;
    });

    if(page==='instructor-dashbroad.html'){
      const dash=await apiRequest('dashboard');
      set('[data-stat-subjects]',dash.stats.subjects);
      set('[data-stat-present]',dash.stats.present_today);
      set('[data-stat-absent]',dash.stats.absent_today);
      const box=$('[data-instructor-subjects]');
      if(box) box.innerHTML=subjects.length?subjects.map((s,i)=>`<div class="subject-item"><div class="subject-symbol ${['','purple','orange'][i%3]}">${esc((s.subject_code||'SUB').slice(0,2))}</div><div class="subject-info"><strong>${esc(s.subject_code)} — ${esc(s.subject_name)}</strong><span>${esc(s.schedule||'Schedule not set')} • ${timeText(s.start_time)} – ${timeText(s.end_time)}</span></div><span class="status active-status">${esc(s.status||'Active')}</span></div>`).join(''):'<p>No subjects assigned to your account yet.</p>';
      const tbody=$('[data-instructor-attendance]');
      if(tbody) tbody.innerHTML=(dash.recent||[]).length?dash.recent.map(r=>`<tr><td>${dateText(r.attendance_date)}</td><td>${esc(r.subject_code)} — ${esc(r.subject_name)}</td><td>${r.present||0}</td><td>${r.absent||0}</td><td>${statusPill('Recorded')}</td></tr>`).join(''):'<tr><td colspan="5">No attendance records yet.</td></tr>';
    }

    if(page==='instructor-subject.html'){
      const dash=await apiRequest('dashboard');
      set('[data-stat-subjects]',dash.stats.subjects||0);
      set('[data-stat-sessions]',dash.stats.sessions_today||0);
      set('[data-subject-count]',`${subjects.length} Subjects`);
      const tbody=$('[data-instructor-subject-table]');
      if(tbody) tbody.innerHTML=subjects.length?subjects.map(s=>`<tr><td><strong>${esc(s.subject_code)}</strong></td><td>${esc(s.subject_name)}</td><td>${esc(s.schedule||'—')}</td><td>${timeText(s.start_time)} – ${timeText(s.end_time)}</td><td>${statusPill(s.status)}</td><td>${esc(s.room||'—')}</td></tr>`).join(''):'<tr><td colspan="6">No subjects assigned yet.</td></tr>';
      const form=$('[data-subject-form]');
      if(form)form.addEventListener('submit',async e=>{
        e.preventDefault();const fd=new FormData(form);const body=Object.fromEntries(fd.entries());body.grace_minutes=Number(body.grace_minutes||15);
        try{const result=await apiRequest('subjects',{method:'POST',body});formMessage(form,result.message);form.reset();setTimeout(()=>location.reload(),500);}
        catch(err){formMessage(form,err.message,true);}
      });
      const manual=$('[data-manual-attendance-form]');
      if(manual)manual.addEventListener('submit',async e=>{
        e.preventDefault();const fd=new FormData(manual);
        try{const result=await apiRequest('attendance',{method:'POST',body:Object.fromEntries(fd.entries())});formMessage(manual,result.message+' Status: '+result.status);}
        catch(err){formMessage(manual,err.message,true);}
      });
      const absent=$('[data-mark-absent-form]');
      if(absent)absent.addEventListener('submit',async e=>{
        e.preventDefault();const fd=new FormData(absent);
        if(!confirm('Mark all enrolled students without a record as absent for this subject and date?'))return;
        try{const result=await apiRequest('mark-absent',{method:'POST',body:Object.fromEntries(fd.entries())});formMessage(absent,`${result.message} (${result.affected} records added)`);}
        catch(err){formMessage(absent,err.message,true);}
      });
    }

    if(page==='dean-dashboard.html'){
      const dash=await apiRequest('dashboard');
      set('[data-stat-instructors]',dash.stats.instructors);
      set('[data-stat-subjects]',dash.stats.subjects);
      set('[data-stat-present]',dash.stats.attendance_today);
      set('[data-stat-alerts]',dash.stats.absence_alerts);
      set('[data-alert-number]',dash.stats.absence_alerts);
      const tbody=$('[data-dean-recent]');
      if(tbody)tbody.innerHTML=(dash.recent||[]).length?dash.recent.map(r=>`<tr><td>${dateText(r.attendance_date)}</td><td>${esc(r.subject_code)}</td><td>${esc(r.instructor_name||'Unassigned')}</td><td>${r.present||0}</td></tr>`).join(''):'<tr><td colspan="4">No attendance records yet.</td></tr>';
    }

    if(page==='dean-subjects.html'){
      const result=await apiRequest('subjects');
      const rows=result.subjects||[];
      const tbody=$('[data-dean-subjects]');
      if(tbody)tbody.innerHTML=rows.length?rows.map(s=>`<tr><td>${esc(s.subject_code)}</td><td>${esc(s.subject_name)}</td><td>${esc(s.department||'—')}</td><td>${esc(s.instructor_name||'Unassigned')}</td></tr>`).join(''):'<tr><td colspan="4">No subjects have been created yet.</td></tr>';
      set('[data-subject-count]',`${rows.length} Subjects`);
      const instructorData=await apiRequest('instructors');
      const sel=$('[data-instructor-options]');
      if(sel)sel.innerHTML='<option value="">Select instructor</option>'+(instructorData.instructors||[]).map(i=>`<option value="${i.id}">${esc(i.full_name)} (${esc(i.employee_id||'')})</option>`).join('');
      const form=$('[data-dean-subject-form]');
      if(form)form.addEventListener('submit',async e=>{
        e.preventDefault();const fd=new FormData(form);const body=Object.fromEntries(fd.entries());body.grace_minutes=Number(body.grace_minutes||15);
        try{const r=await apiRequest('subjects',{method:'POST',body});formMessage(form,r.message);form.reset();setTimeout(()=>location.reload(),500);}
        catch(err){formMessage(form,err.message,true);}
      });
      const enroll=$('[data-enroll-form]');
      if(enroll)enroll.addEventListener('submit',async e=>{
        e.preventDefault();const fd=new FormData(enroll);
        try{const r=await apiRequest('enroll',{method:'POST',body:Object.fromEntries(fd.entries())});formMessage(enroll,r.message);enroll.reset();}
        catch(err){formMessage(enroll,err.message,true);}
      });
      const rfid=$('[data-rfid-assign-form]');
      if(rfid)rfid.addEventListener('submit',async e=>{
        e.preventDefault();const fd=new FormData(rfid);
        try{const r=await apiRequest('rfid-assign',{method:'POST',body:Object.fromEntries(fd.entries())});formMessage(rfid,r.message);rfid.reset();}
        catch(err){formMessage(rfid,err.message,true);}
      });
    }

    if(page==='dean-instructors.html'){
      const data=await apiRequest('instructors');const rows=data.instructors||[];
      const tbody=$('[data-dean-instructors]');
      if(tbody)tbody.innerHTML=rows.length?rows.map(i=>`<tr><td>${esc(i.employee_id||'—')}</td><td>${esc(i.full_name)}</td><td>${esc(i.department||'—')}</td><td>${esc(i.email)}</td><td>${statusPill(i.status)}</td></tr>`).join(''):'<tr><td colspan="5">No instructor accounts registered yet.</td></tr>';
      set('[data-instructor-count]',`${rows.length} Instructors`);
    }

    if(page==='dean-alerts.html'){
      const data=await apiRequest('alerts');const alerts=data.alerts||[];
      const tbody=$('[data-dean-alerts]');
      if(tbody)tbody.innerHTML=alerts.length?alerts.map(a=>`<tr><td>${esc(a.student_id||'—')}</td><td>${esc(a.full_name)}</td><td>${esc(a.subject_code)}</td><td>${esc(a.instructor_name||'Unassigned')}</td><td>${a.absence_count}</td><td>${statusPill('Alert')} <button type="button" class="small-action" data-send-reminder data-student="${a.student_db_id}">Send reminder</button></td></tr>`).join(''):'<tr><td colspan="6">No repeated absence alerts found.</td></tr>';
      set('[data-alert-three]',alerts.filter(a=>Number(a.absence_count)>=3).length);
      set('[data-alert-two]',alerts.filter(a=>Number(a.absence_count)===2).length);
      const students=await apiRequest('students');
      set('[data-regular-students]',Math.max(0,(students.students||[]).length-alerts.length));
      $$('[data-send-reminder]').forEach(button=>button.addEventListener('click',async()=>{
        const msg=prompt('Enter reminder message for this student:','Please contact your instructor regarding your recent absences.');
        if(!msg)return;
        try{const r=await apiRequest('notifications',{method:'POST',body:{operation:'send',student_id:Number(button.dataset.student),title:'Attendance reminder',message:msg}});alert(r.message);}
        catch(err){alert(err.message);}
      }));
      const generalReminder=$('[data-reminder]');
      if(generalReminder)generalReminder.addEventListener('click',()=>{const node=$('#reminderMessage');if(node)node.textContent='Select a student and use the Send reminder action in the alerts table.';});
    }

    if(page==='student-dashboard.html'){
      const dash=await apiRequest('dashboard');const st=dash.stats||{};
      set('[data-stat-subjects]',st.subjects||0);set('[data-stat-present]',st.present||0);set('[data-stat-late]',st.late||0);set('[data-stat-absent]',st.absent||0);
      const tbody=$('[data-student-recent]');const recent=dash.recent||[];
      if(tbody)tbody.innerHTML=recent.length?recent.map(a=>`<tr><td>${dateText(a.attendance_date)}</td><td>${esc(a.subject_code)} — ${esc(a.subject_name)}</td><td>${timeText(a.time_in)}</td><td>${statusPill(a.status)}</td></tr>`).join(''):'<tr><td colspan="4">No attendance records yet.</td></tr>';
      const n=await apiRequest('notifications');set('[data-notification-count]',(n.notifications||[]).length);const noticeBox=$('[data-student-notice-preview]');
      if(noticeBox)noticeBox.innerHTML=(n.notifications||[]).slice(0,2).map(x=>`<div class="notice ${esc(x.type)}"><strong>${esc(x.title)}</strong><p>${esc(x.message)}</p><small>${dateText(String(x.created_at||'').slice(0,10))}</small></div>`).join('')||'<p>No notifications yet.</p>';
      const preview=$('[data-student-subject-preview]');
      if(preview)preview.innerHTML=subjects.slice(0,3).map(x=>`<div class="subject-row"><div><strong>${esc(x.subject_code)} - ${esc(x.subject_name)}</strong><p>Instructor: ${esc(x.instructor_name||'Not assigned')}</p></div><span>${esc(x.schedule||'Schedule not set')} ${timeText(x.start_time)} - ${timeText(x.end_time)}</span></div>`).join('')||'<p>No enrolled subjects yet.</p>';
    }

    if(page==='student-attendance.html'){
      const data=await apiRequest('attendance');const records=data.attendance||[];
      const dateFilter=$('[data-attendance-date-filter]'),subjectFilter=$('[data-attendance-subject-filter]'),statusFilter=$('[data-attendance-status-filter]');
      if(subjectFilter){subjectFilter.innerHTML='<option value="">All Subjects</option>'+subjects.map(s=>`<option value="${s.id}">${esc(s.subject_code)} — ${esc(s.subject_name)}</option>`).join('');}
      const tbody=$('[data-student-attendance]');
      const render=()=>{
        const filtered=records.filter(a=>(!dateFilter?.value||a.attendance_date===dateFilter.value)&&(!subjectFilter?.value||String(a.subject_id)===subjectFilter.value)&&(!statusFilter?.value||String(a.status).toLowerCase()===statusFilter.value.toLowerCase()));
        if(tbody)tbody.innerHTML=filtered.length?filtered.map(a=>`<tr><td>${dateText(a.attendance_date)}</td><td>${esc(a.subject_code)} — ${esc(a.subject_name)}</td><td>${timeText(a.time_in)}</td><td>${statusPill(a.status)}</td></tr>`).join(''):'<tr><td colspan="4">No matching attendance records.</td></tr>';
      };
      [dateFilter,subjectFilter,statusFilter].filter(Boolean).forEach(el=>el.addEventListener('change',render));render();
    }

    if(page==='student-subjects.html'){
      const box=$('[data-student-subjects]');
      if(box)box.innerHTML=subjects.map(s=>`<div class="subject-card"><h3>${esc(s.subject_code)} - ${esc(s.subject_name)}</h3><p>Instructor: ${esc(s.instructor_name||'Not assigned')}</p><p>Schedule: ${esc(s.schedule||'Not set')} | ${timeText(s.start_time)} - ${timeText(s.end_time)}</p><p>Room: ${esc(s.room||'Not set')}</p></div>`).join('')||'<p>You are not enrolled in any subjects yet.</p>';
    }

    if(page==='student-notifications.html'){
      const data=await apiRequest('notifications');const box=$('[data-student-notifications]');const items=data.notifications||[];set('[data-notification-count]',items.length);
      if(box)box.innerHTML=items.map(n=>`<div class="notice ${esc(n.type)}"><strong>${esc(n.title)}</strong><p>${esc(n.message)}</p><small>${esc(n.created_at||'')}</small>${Number(n.is_read)===0?` <button type="button" class="small-action" data-read-notification="${n.id}">Mark as read</button>`:''}</div>`).join('')||'<p>No notifications yet.</p>';
      $$('[data-read-notification]').forEach(button=>button.addEventListener('click',async()=>{try{await apiRequest('notifications',{method:'POST',body:{operation:'read',id:Number(button.dataset.readNotification)}});location.reload();}catch(err){alert(err.message);}}));
    }
  } catch(error) {
    const message=document.createElement('p');
    message.className='system-error';
    message.textContent='Unable to load live data: '+error.message;
    const main=$('main')||$('.content');
    if(main)main.prepend(message);
  }
});
