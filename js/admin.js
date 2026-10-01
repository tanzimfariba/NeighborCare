(() => {
  const html = document.documentElement;
  html.dataset.theme = localStorage.getItem('nc-theme') || 'light';
  const toggle = document.querySelector('#admin-theme-toggle');
  toggle?.addEventListener('click', () => {
    const next = html.dataset.theme === 'dark' ? 'light' : 'dark';
    html.dataset.theme = next;
    localStorage.setItem('nc-theme', next);
  });

  document.querySelector('#admin-menu-toggle')?.addEventListener('click', () => {
    document.querySelector('.admin-sidebar')?.classList.toggle('open');
  });

  document.querySelectorAll('.admin-topbar .icon-btn').forEach(button => {
    if (button.querySelector('[data-lucide="bell"]')) {
      button.addEventListener('click', () => { window.location.href = 'admin-notifications.html'; });
    }
  });

  document.querySelectorAll('[data-filter-table]').forEach(input => {
    input.addEventListener('input', () => {
      const table = document.querySelector(input.dataset.filterTable);
      if (!table) return;
      const q = input.value.toLowerCase().trim();
      table.querySelectorAll('tbody tr').forEach(row => {
        row.style.display = row.innerText.toLowerCase().includes(q) ? '' : 'none';
      });
    });
  });

  document.querySelectorAll('[data-select-filter]').forEach(select => {
    select.addEventListener('change', () => {
      const table = document.querySelector(select.dataset.selectFilter);
      if (!table) return;
      const value = select.value.toLowerCase();
      table.querySelectorAll('tbody tr').forEach(row => {
        row.style.display = !value || row.innerText.toLowerCase().includes(value) ? '' : 'none';
      });
    });
  });

  document.querySelectorAll('[data-modal]').forEach(btn => btn.addEventListener('click', () => {
    const modal = document.querySelector(btn.dataset.modal);
    modal?.classList.add('open');
  }));
  document.querySelectorAll('[data-close-modal]').forEach(btn => btn.addEventListener('click', () => {
    btn.closest('.admin-modal')?.classList.remove('open');
  }));
})();

(() => {
  const apiUrl = '../backend/admin-api.php';
  const page = window.location.pathname.split('/').pop();
  const content = document.querySelector('.admin-content');
  const tableByPage = {
    'admin-users.html': '#users-table',
    'admin-requests.html': '#requests-table',
    'admin-reports.html': '#reports-table',
    'admin-announcements.html': '#announcements-table'
  };
  const number = value => Number(value || 0).toLocaleString();
  const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  })[char]);
  const displayDate = value => {
    if (!value) return '—';
    const date = new Date(String(value).replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
  };
  const statusClass = value => {
    const key = String(value || '').toLowerCase().replaceAll('_', '-');
    return ['open', 'in-progress', 'completed', 'closed', 'active', 'pending', 'banned', 'reviewed', 'dismissed'].includes(key) ? `status-${key}` : 'status-active';
  };
  const request = async (action, data = null, query = '') => {
    const options = data === null ? { credentials: 'same-origin' } : {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...data, action })
    };
    const response = await fetch(`${apiUrl}?action=${encodeURIComponent(action)}${query}`, options);
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(result.message || 'Could not load admin data.');
    return result;
  };
  const showMessage = (text, isError = true) => {
    if (!content) return;
    let message = content.querySelector('.admin-data-message');
    if (!message) {
      message = document.createElement('p');
      message.className = 'admin-data-message';
      message.setAttribute('role', 'status');
      content.prepend(message);
    }
    message.textContent = text;
    message.style.color = isError ? 'var(--clr-danger)' : 'var(--clr-primary)';
  };
  const clearTable = selector => {
    const table = document.querySelector(selector);
    const body = table?.querySelector('tbody');
    if (!body) return;
    const columns = table.querySelectorAll('thead th').length || 1;
    body.innerHTML = `<tr><td colspan="${columns}">Loading database records...</td></tr>`;
  };
  const renderRows = (selector, rows, emptyText, renderRow) => {
    const table = document.querySelector(selector);
    const body = table?.querySelector('tbody');
    if (!body) return;
    if (!rows.length) {
      body.innerHTML = `<tr><td colspan="${table.querySelectorAll('thead th').length || 1}">${escapeHtml(emptyText)}</td></tr>`;
      return;
    }
    body.innerHTML = rows.map(renderRow).join('');
    window.lucide?.createIcons();
  };
  const selectHtml = (attribute, id, current, options) => `<select class="filter-select" data-${attribute}="${Number(id)}" aria-label="Change status">${options.map(([value, label]) => `<option value="${value}"${value === current ? ' selected' : ''}>${label}</option>`).join('')}</select>`;
  const personHtml = (first, last, email, userId) => {
    const name = `${first || ''} ${last || ''}`.trim() || 'Unknown user';
    const initials = name.split(/\s+/).slice(0, 2).map(part => part.charAt(0)).join('').toUpperCase();
    return `<div class="admin-person"><span class="mini-avatar">${escapeHtml(initials)}</span><div><a class="admin-user-profile-link" href="admin-user-profile.html?user_id=${Number(userId)}">${escapeHtml(name)}</a><small>${escapeHtml(email || '')}</small></div></div>`;
  };
  const setMetrics = values => document.querySelectorAll('.admin-stat-value').forEach((element, index) => {
    if (values[index] !== undefined) element.textContent = values[index];
  });
  const setLabels = values => document.querySelectorAll('.admin-stat-change').forEach((element, index) => {
    if (values[index] !== undefined) element.textContent = values[index];
  });
  const setBars = rows => {
    const bars = document.querySelectorAll('.chart .bar-wrap');
    const max = Math.max(1, ...rows.map(row => Number(row.total)));
    bars.forEach((wrap, index) => {
      const row = rows[index];
      const bar = wrap.querySelector('.bar');
      const label = wrap.querySelector('.bar-label');
      if (bar) bar.style.height = row ? `${Math.max(0, Number(row.total) / max * 100)}%` : '0%';
      if (label) label.textContent = row?.label || '—';
    });
  };
  const setLegend = (selector, rows) => {
    const colors = ['#2d8068', '#d4a017', '#5680a5', '#87958c', '#bb6651', '#7e9a48'];
    const legend = document.querySelector(selector);
    if (!legend) return;
    const total = rows.reduce((sum, row) => sum + Number(row.total), 0);
    legend.replaceChildren();
    rows.forEach((row, index) => {
      const item = document.createElement('div');
      item.className = 'legend-row';
      item.innerHTML = `<span class="legend-dot" style="background:${colors[index % colors.length]}"></span>${escapeHtml(row.label || row.name)} <strong>${total ? Math.round(Number(row.total) / total * 100) : 0}%</strong>`;
      legend.append(item);
    });
    const donut = legend.closest('.donut-wrap')?.querySelector('.donut');
    if (donut) {
      let start = 0;
      const segments = rows.map((row, index) => {
        const end = start + (total ? Number(row.total) / total * 100 : 0);
        const segment = `${colors[index % colors.length]} ${start}% ${end}%`;
        start = end;
        return segment;
      });
      donut.style.background = `conic-gradient(${segments.length ? segments.join(',') : '#d9dfda 0% 100%'})`;
    }
  };
  const setReportBadge = count => document.querySelectorAll('a[href="admin-reports.html"] .nav-badge').forEach(badge => { badge.textContent = number(count); });

  function clearStaticData() {
    if (!content) return;
    document.querySelectorAll('.admin-profile strong').forEach(element => { element.textContent = '—'; });
    document.querySelectorAll('.admin-profile span').forEach(element => { element.textContent = ''; });
    document.querySelectorAll('.admin-avatar').forEach(element => { element.textContent = '—'; });
    setReportBadge(0);
    document.querySelectorAll('.admin-topbar .badge-dot').forEach(dot => { dot.hidden = true; });
    if (tableByPage[page]) clearTable(tableByPage[page]);
    if (page === 'admin-dashboard.html') {
      setMetrics(['—', '—', '—', '—']);
      setLabels(['', '', '', '']);
      clearTable('.admin-content table');
      setBars([]);
      setLegend('.donut-wrap .legend', []);
    }
    if (page === 'admin-reports.html' || page === 'admin-statistics.html') setMetrics(['—', '—', '—', '—']);
    if (page === 'admin-statistics.html') {
      setLabels(['', '', '', '']);
      setBars([]);
      setLegend('.donut-wrap .legend', []);
    }
    if (page === 'admin-notifications.html') {
      document.querySelector('#notification-list')?.replaceChildren();
      const count = document.querySelector('#unread-count');
      if (count) count.textContent = '0';
    }
    if (page === 'admin-settings.html') {
      document.querySelectorAll('.admin-form-group input').forEach(input => { input.value = ''; });
      document.querySelectorAll('.switch').forEach(toggle => toggle.classList.remove('on'));
    }
  }

  function renderDashboard(data) {
    const summary = data.summary;
    setMetrics([number(summary.users), number(summary.active_requests), number(summary.open_reports), number(summary.announcements)]);
    setLabels(['Accounts in database', 'Open or in progress', 'Need review', 'Published']);
    setBars(data.monthly_requests);
    setLegend('.admin-grid-2 .donut-wrap .legend', Object.entries(data.request_status).map(([label, total]) => ({ label: label.replace('_', ' '), total })));
    renderRows('.admin-content table', data.recent_requests, 'No requests have been submitted.', row => `<tr><td><strong>${escapeHtml(row.title)}</strong></td><td>${escapeHtml(row.resident)}</td><td>${escapeHtml(row.category)}</td><td><span class="status ${row.urgency.toLowerCase() === 'high' ? 'status-banned' : row.urgency.toLowerCase() === 'medium' ? 'status-pending' : 'status-active'}">${escapeHtml(row.urgency)}</span></td><td><span class="status ${statusClass(row.status)}">${escapeHtml(row.status.replace('_', ' '))}</span></td><td>${escapeHtml(displayDate(row.created_at))}</td></tr>`);
    setReportBadge(summary.open_reports);
  }

  function renderUsers(data) {
    renderRows('#users-table', data.users, 'No accounts found.', row => `<tr><td>${personHtml(row.first_name, row.last_name, row.email, row.user_id)}</td><td>${escapeHtml(row.neighborhood || '—')}</td><td>${escapeHtml(row.role)}</td><td><span class="status ${statusClass(row.status)}">${escapeHtml(row.status)}</span></td><td>${escapeHtml(displayDate(row.created_at))}</td><td>${row.role === 'resident' ? selectHtml('user-status', row.user_id, row.status, [['active', 'Active'], ['pending', 'Pending'], ['banned', 'Banned']]) : '—'}</td></tr>`);
  }

  function renderUserProfile(data) {
    const user = data.user;
    const fullName = `${user.first_name} ${user.last_name}`.trim();
    document.querySelector('#user-profile-name').textContent = fullName;
    document.querySelector('#user-profile-summary').textContent = `${user.role} account · ${user.status}`;
    document.title = `${fullName} — User Profile`;
    const values = {
      'profile-email': user.email,
      'profile-phone': user.phone,
      'profile-neighborhood': user.neighborhood,
      'profile-address': user.address,
      'profile-role': user.role,
      'profile-status': user.status,
      'profile-created': displayDate(user.created_at),
      'profile-department': user.department,
      'profile-admin-level': user.admin_level,
      'profile-two-factor': Number(user.two_factor_enabled) ? 'Enabled' : 'Disabled',
      'profile-points': number(user.points),
      'profile-newsletter': Number(user.newsletter) ? 'Subscribed' : 'Not subscribed'
    };
    Object.entries(values).forEach(([id, value]) => {
      const element = document.getElementById(id);
      if (element) element.textContent = value || '—';
    });
  }

  function renderRequests(data, selector = '#requests-table') {
    const categorySelects = document.querySelectorAll('select[data-select-filter="#requests-table"]');
    const categorySelect = categorySelects[2];
    if (categorySelect && data.categories) {
      categorySelect.replaceChildren(new Option('All categories', ''));
      data.categories.forEach(category => categorySelect.add(new Option(category.name, category.name.toLowerCase())));
    }
    renderRows(selector, data.requests, 'No help requests have been submitted.', row => `<tr><td><strong>${escapeHtml(row.title)}</strong><small style="display:block;color:var(--clr-text-muted)">#REQ-${number(row.request_id)}</small></td><td>${escapeHtml(row.resident)}</td><td>${escapeHtml(row.category)}</td><td><span class="status ${row.urgency.toLowerCase() === 'high' ? 'status-banned' : row.urgency.toLowerCase() === 'medium' ? 'status-pending' : 'status-active'}">${escapeHtml(row.urgency)}</span></td><td><span class="status ${statusClass(row.status)}">${escapeHtml(row.status.replace('_', ' '))}</span></td><td>${escapeHtml(row.location)}</td><td>${selectHtml('request-status', row.request_id, row.status, [['open', 'Open'], ['in_progress', 'In progress'], ['completed', 'Completed'], ['closed', 'Closed']])}</td></tr>`);
  }

  function renderReports(data) {
    const total = Object.values(data.counts).reduce((sum, count) => sum + Number(count), 0);
    setMetrics([number(total), number(data.counts.pending), number(data.counts.reviewed), number(data.counts.dismissed)]);
    document.querySelectorAll('.admin-stat-label').forEach((label, index) => {
      const labels = ['Total reports', 'Pending reports', 'Reviewed reports', 'Dismissed reports'];
      if (labels[index] !== undefined && page === 'admin-reports.html') label.textContent = labels[index];
    });
    setReportBadge(data.counts.pending);
    renderRows('#reports-table', data.reports, 'No reports have been filed.', row => {
      const reportedUser = row.reported_user_id
        ? `<a class="admin-user-profile-link" href="admin-user-profile.html?user_id=${Number(row.reported_user_id)}">${escapeHtml(row.reported_user || `User #${row.reported_user_id}`)}</a><small style="display:block;color:var(--clr-text-muted)">Account: ${escapeHtml(row.reported_user_status || 'unknown')}</small>`
        : '<span>No user account specified</span>';
      const request = row.reported_request_id
        ? `<small style="display:block;margin-top:5px;color:var(--clr-text-muted)">Request #${number(row.reported_request_id)}${row.reported_request ? `: ${escapeHtml(row.reported_request)}` : ''}</small>`
        : '';
      const target = `<div>${reportedUser}${request}</div>`;
      const accountStatus = row.reported_user_status === 'banned' ? 'active' : 'banned';
      const accountAction = Number(row.reported_user_id) && row.reported_user_role === 'resident'
        ? `<button type="button" class="btn-action btn-action--secondary" data-report-account-action="${Number(row.report_id)}" data-account-status="${accountStatus}">${accountStatus === 'banned' ? 'Suspend account' : 'Restore account'}</button>`
        : '';
      return `<tr><td><strong>#RPT-${number(row.report_id)}</strong></td><td>${escapeHtml(row.reporter)}</td><td>${target}</td><td>${escapeHtml(row.reason)}</td><td><span class="status ${statusClass(row.status)}">${escapeHtml(row.status)}</span></td><td>${escapeHtml(displayDate(row.created_at))}</td><td><div class="report-admin-actions">${selectHtml('report-status', row.report_id, row.status, [['pending', 'Pending'], ['reviewed', 'Reviewed'], ['dismissed', 'Dismissed']])}${accountAction}</div></td></tr>`;
    });
  }

  function renderAnnouncements(data) {
    renderRows('#announcements-table', data.announcements, 'No announcements have been published.', row => `<tr><td><strong>${escapeHtml(row.title)}</strong><small style="display:block;color:var(--clr-text-muted)">${escapeHtml(row.content)}</small></td><td>${escapeHtml(row.author)}</td><td>${escapeHtml(displayDate(row.created_at))}</td><td>${number(row.reach)} users</td><td><button class="table-action danger" title="Delete announcement" aria-label="Delete announcement" data-announcement-delete="${Number(row.announcement_id)}"><i data-lucide="trash-2"></i></button></td></tr>`);
  }

  function renderNotifications(data) {
    const list = document.querySelector('#notification-list');
    if (!list) return;
    list.replaceChildren();
    let unread = 0;
    data.notifications.forEach((item, index) => {
      const isUnread = Number(item.is_read) === 0;
      if (isUnread) unread++;
      const system = /system|settings|backup/i.test(item.type || '');
      const article = document.createElement('article');
      article.className = `admin-notification-item${isUnread ? ' is-unread' : ''}`;
      article.dataset.status = isUnread ? 'unread' : 'read';
      article.dataset.type = system ? 'system' : 'community';
      article.dataset.order = String(index + 1);
      article.innerHTML = `<div class="admin-notification-icon${isUnread ? ' is-alert' : ''}"><i data-lucide="${system ? 'settings-2' : 'bell'}"></i></div><div class="admin-notification-copy"><div class="admin-notification-item-head"><h3>${escapeHtml(item.title)}</h3><time>${escapeHtml(displayDate(item.created_at))}</time></div><p>${escapeHtml(item.message)}</p><button class="admin-notification-action" data-mark-read="${Number(item.notification_id)}">${isUnread ? 'Mark as read' : 'Mark as unread'}</button></div>${isUnread ? '<span class="admin-notification-unread" aria-label="Unread"></span>' : ''}`;
      list.append(article);
    });
    const count = document.querySelector('#unread-count');
    if (count) count.textContent = number(unread);
    const latest = document.querySelector('.admin-notification-summary > div:nth-child(2) strong');
    if (latest) latest.textContent = data.notifications.length ? displayDate(data.notifications[0].created_at) : '—';
    window.lucide?.createIcons();
  }

  async function loadSettings() {
    const data = await request('settings');
    const inputs = document.querySelectorAll('.admin-form-group input');
    [data.profile.first_name, data.profile.last_name, data.profile.email, data.profile.department || ''].forEach((value, index) => {
      if (inputs[index]) inputs[index].value = value || '';
    });
    const keys = {
      'Two-factor authentication': 'two_factor_enabled',
      'New user registration': 'registration_enabled',
      'Request moderation': 'moderation_required',
      'System notifications': 'admin_notifications_enabled'
    };
    document.querySelectorAll('.switch').forEach(toggle => {
      const label = toggle.parentElement.querySelector('strong')?.textContent.trim();
      const enabled = Boolean(data.settings[keys[label]]);
      toggle.classList.toggle('on', enabled);
      toggle.setAttribute('role', 'switch');
      toggle.setAttribute('aria-checked', String(enabled));
      toggle.tabIndex = 0;
      toggle.dataset.settingKey = keys[label] || '';
    });
  }

  async function loadPage() {
    if (!content) return;
    clearStaticData();
    try {
      const navigation = await request('navigation');
      const fullName = `${navigation.profile.first_name} ${navigation.profile.last_name}`.trim();
      const initials = fullName.split(/\s+/).slice(0, 2).map(part => part.charAt(0)).join('').toUpperCase();
      document.querySelectorAll('.admin-profile strong').forEach(element => { element.textContent = fullName; });
      document.querySelectorAll('.admin-profile span').forEach(element => { element.textContent = navigation.profile.admin_level === 'manager' ? 'Platform Manager' : 'Moderator'; });
      document.querySelectorAll('.admin-avatar').forEach(element => { element.textContent = initials; });
      setReportBadge(navigation.pending_reports);
      document.querySelectorAll('.admin-topbar .badge-dot').forEach(dot => { dot.hidden = navigation.unread_notifications < 1; });
      if (page === 'admin-dashboard.html') renderDashboard(await request('dashboard'));
      else if (page === 'admin-users.html') renderUsers(await request('users'));
      else if (page === 'admin-user-profile.html') {
        const userId = new URLSearchParams(window.location.search).get('user_id') || '';
        renderUserProfile(await request('user_profile', null, `&user_id=${encodeURIComponent(userId)}`));
      }
      else if (page === 'admin-requests.html') renderRequests(await request('requests'));
      else if (page === 'admin-reports.html') renderReports(await request('reports'));
      else if (page === 'admin-announcements.html') renderAnnouncements(await request('announcements'));
      else if (page === 'admin-statistics.html') await loadStatistics();
      else if (page === 'admin-notifications.html') renderNotifications(await request('notifications'));
      else if (page === 'admin-settings.html') await loadSettings();
    } catch (error) {
      if (tableByPage[page]) renderRows(tableByPage[page], [], 'Database records unavailable.');
      if (page === 'admin-dashboard.html') renderRows('.admin-content table', [], 'Database records unavailable.');
      if (page === 'admin-user-profile.html') {
        document.querySelector('#user-profile-name').textContent = 'Profile unavailable';
        document.querySelector('#user-profile-summary').textContent = error.message || 'Could not load this user profile.';
      }
      showMessage(error.message || 'Could not load admin data.');
    }
  }

  async function loadStatistics() {
    const period = document.querySelector('.admin-content select');
    const selection = period?.selectedOptions[0]?.textContent || 'Last 30 days';
    const days = selection.includes('90') ? 90 : selection.toLowerCase().includes('year') ? 365 : 30;
    const data = await request('statistics', null, `&days=${days}`);
    setMetrics([number(data.summary.users), number(data.summary.requests_created), number(data.summary.requests_completed), number(data.summary.offers)]);
    setLabels(['Accounts', `In last ${days} days`, `${data.summary.completion_rate}% completion`, `In last ${days} days`]);
    setBars(data.monthly_requests);
    setLegend('.donut-wrap .legend', data.categories.map(row => ({ ...row, label: row.name })));
  }

  document.addEventListener('change', async event => {
    const control = event.target;
    let action;
    let payload;
    if (control.matches('[data-user-status]')) {
      action = 'user_status';
      payload = { user_id: control.dataset.userStatus, status: control.value };
    } else if (control.matches('[data-request-status]')) {
      action = 'request_status';
      payload = { request_id: control.dataset.requestStatus, status: control.value };
    } else if (control.matches('[data-report-status]')) {
      action = 'report_status';
      payload = { report_id: control.dataset.reportStatus, status: control.value };
    } else if (page === 'admin-statistics.html' && control.matches('.admin-content select')) {
      await loadPage();
      return;
    }
    if (!action) return;
    try {
      await request(action, payload);
      showMessage('Saved to the database.', false);
      await loadPage();
    } catch (error) {
      showMessage(error.message || 'Could not save this change.');
      await loadPage();
    }
  });

  document.addEventListener('click', async event => {
    const reportAccountAction = event.target.closest('[data-report-account-action]');
    if (reportAccountAction) {
      const status = reportAccountAction.dataset.accountStatus;
      const confirmMessage = status === 'banned'
        ? 'Suspend this reported account? The account will be blocked from signing in.'
        : 'Restore this account and allow it to sign in again?';
      if (!window.confirm(confirmMessage)) return;
      try {
        await request('report_account_action', { report_id: reportAccountAction.dataset.reportAccountAction, status });
        showMessage(status === 'banned' ? 'Account suspended. The reporter has been notified.' : 'Account restored. The reporter has been notified.', false);
        await loadPage();
      } catch (error) {
        showMessage(error.message || 'Could not apply the account action.');
      }
      return;
    }

    const removeAnnouncement = event.target.closest('[data-announcement-delete]');
    if (removeAnnouncement) {
      if (!window.confirm('Delete this announcement?')) return;
      try {
        await request('announcement_delete', { announcement_id: removeAnnouncement.dataset.announcementDelete });
        await loadPage();
      } catch (error) { showMessage(error.message || 'Could not delete the announcement.'); }
      return;
    }

    const button = event.target.closest('button');
    if (!button) return;
    if (page === 'admin-announcements.html' && button.classList.contains('admin-btn-primary') && button.textContent.toLowerCase().includes('create announcement')) {
      const title = window.prompt('Announcement title');
      if (!title) return;
      const body = window.prompt('Announcement message');
      if (!body) return;
      try {
        await request('announcement_create', { title, content: body });
        showMessage('Announcement published.', false);
        await loadPage();
      } catch (error) { showMessage(error.message || 'Could not publish the announcement.'); }
    }

    if (page === 'admin-settings.html' && button.classList.contains('admin-btn-primary') && button.textContent.toLowerCase().includes('save changes')) {
      const inputs = document.querySelectorAll('.admin-form-group input');
      try {
        await request('profile_update', { first_name: inputs[0]?.value, last_name: inputs[1]?.value, email: inputs[2]?.value, department: inputs[3]?.value });
        showMessage('Profile saved to the database.', false);
      } catch (error) { showMessage(error.message || 'Could not save the profile.'); }
    }

    if (page === 'admin-settings.html' && button.textContent.toLowerCase().includes('change password')) {
      const currentPassword = window.prompt('Current password');
      if (currentPassword === null) return;
      const newPassword = window.prompt('New password (12+ characters, uppercase, number, symbol)');
      if (newPassword === null) return;
      try {
        await request('password_update', { current_password: currentPassword, new_password: newPassword });
        showMessage('Password changed.', false);
      } catch (error) { showMessage(error.message || 'Could not change the password.'); }
    }

    if (page === 'admin-notifications.html' && button.id === 'mark-all-read') {
      try { await request('notifications_read_all', {}); await loadPage(); }
      catch (error) { showMessage(error.message || 'Could not update notifications.'); }
    }
  }, true);

  document.addEventListener('click', async event => {
    const toggle = event.target.closest('.switch[data-setting-key]');
    if (!toggle) return;
    event.preventDefault();
    const key = toggle.dataset.settingKey;
    if (!key) return;
    const enabled = !toggle.classList.contains('on');
    toggle.classList.toggle('on', enabled);
    toggle.setAttribute('aria-checked', String(enabled));
    try {
      await request('settings_update', { key, value: enabled });
      showMessage('Setting saved.', false);
    } catch (error) {
      toggle.classList.toggle('on', !enabled);
      toggle.setAttribute('aria-checked', String(!enabled));
      showMessage(error.message || 'Could not save setting.');
    }
  });

  document.addEventListener('keydown', event => {
    const toggle = event.target.closest('.switch[data-setting-key]');
    if (toggle && (event.key === 'Enter' || event.key === ' ')) {
      event.preventDefault();
      toggle.click();
    }
  });

  document.addEventListener('click', event => {
    const markRead = event.target.closest('#notification-list [data-mark-read]');
    if (!markRead) return;
    const item = markRead.closest('.admin-notification-item');
    const isRead = item?.dataset.status !== 'read';
    request('notification_read', { notification_id: markRead.dataset.markRead, is_read: isRead })
      .then(() => loadPage())
      .catch(error => showMessage(error.message || 'Could not update notification.'));
  }, true);

  loadPage();
})();
