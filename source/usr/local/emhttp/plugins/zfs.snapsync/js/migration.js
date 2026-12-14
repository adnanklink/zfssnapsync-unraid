(() => {
  'use strict';
  const [statusUrl, actionUrl] = JSON.parse(document.getElementById('migration-options').textContent);
  const confirmation = byId('migrate-review-confirm');
  const datasetSelect = byId('migrate_dataset');
  const backButton = byId('migrate_back');
  const startButton = byId('migrate_start');
  let step = 'selection';
  let startBusy = false;
  let reviewedDataset = '', lastPreview = null, lastDocker = null, lastStatus = {};

  function showStep(next, focus = false) {
    const monitoring = next === 'monitor';
    const liveRows = monitoring && statusMatchesSelectedDataset(lastStatus) && (lastStatus.isActive || lastStatus.isStale);
    byId('migration-selection').hidden = next !== 'selection';
    byId('migration-folders').hidden = next !== 'review' && !liveRows;
    byId('migration-containers').hidden = byId('migration-folders').hidden;
    byId('migration-approval').hidden = next !== 'review';
    byId('migration-monitor').hidden = !monitoring;
    byId('migration-log').hidden = !monitoring;
    backButton.hidden = next === 'selection' || !!(lastStatus.isActive || lastStatus.isStale || lastStatus.recoveryPending);
    if (next === step) return;
    step = next;
    const active = ['selection', 'review', 'monitor'].indexOf(step);
    Array.from(byId('migration-steps').children).forEach((item, index) => {
      if (index === active) item.setAttribute('aria-current', 'step');
      else item.removeAttribute('aria-current');
    });
    if (focus) {
      if (step === 'selection') datasetSelect.focus();
      else byId(monitoring ? 'migration-monitor' : 'migration-folders').querySelector('h3').focus();
    }
  }

  function invalidateReview() {
    confirmation.checked = false;
    reviewedDataset = '';
    lastPreview = null;
    lastDocker = null;
  }

  function byId(id) {
    return document.getElementById(id);
  }

  function escapeHtml(text) {
    return String(text)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatBytes(value) {
    var bytes = parseInt(value, 10);
    if (isNaN(bytes) || bytes < 0) {
      return '-';
    }
    if (bytes < 1024) {
      return bytes + ' B';
    }
    var units = ['KB', 'MB', 'GB', 'TB', 'PB'];
    var size = bytes / 1024;
    var unitIndex = 0;
    while (size >= 1024 && unitIndex < units.length - 1) {
      size /= 1024;
      unitIndex += 1;
    }
    return size.toFixed(size >= 100 ? 0 : 1) + ' ' + units[unitIndex];
  }

  function progressHtml(percent) {
    var value = parseInt(percent, 10);
    if (isNaN(value) || value < 0) {
      value = 0;
    }
    if (value > 100) {
      value = 100;
    }
    return ''
      + '<div class="zfsas-progress">'
      + '<div class="zfsas-progress-track"><div class="zfsas-progress-fill" style="width:' + value + '%;"></div></div>'
      + '<div class="zfsas-progress-text">' + value + '%</div>'
      + '</div>';
  }

  function stateChip(label, kind) {
    var classes = 'zfsas-chip';
    if (kind === 'warn') {
      classes += ' warn';
    } else if (kind === 'error') {
      classes += ' error';
    }
    return '<span class="' + classes + '">' + escapeHtml(label) + '</span>';
  }

  function renderFeedback(message, kind) {
    var el = byId('migrate_feedback');
    if (!el) {
      return;
    }
    if (!message) {
      el.innerHTML = '';
      return;
    }
    var cls = 'zfsas-alert zfsas-alert-info';
    if (kind === 'error') {
      cls = 'zfsas-alert zfsas-alert-error';
    } else if (kind === 'warn') {
      cls = 'zfsas-alert zfsas-alert-warn';
    }
    el.innerHTML = '<div class="' + cls + '">' + escapeHtml(message) + '</div>';
  }

  function renderPageStatus(message, isError) {
    var el = byId('migrate_page_status');
    if (!el) {
      return;
    }
    el.textContent = message;
    el.classList.toggle('error', !!isError);
  }

  function normalizeStateLabel(value) {
    if (!value) {
      return 'Idle';
    }
    return String(value).replace(/_/g, ' ').replace(/\b\w/g, function (letter) {
      return letter.toUpperCase();
    });
  }

  function selectedDatasetValue() {
    var el = byId('migrate_dataset');
    return el ? String(el.value || '') : '';
  }

  function updateMigrationControls(status, hasSelectedDataset) {
    var previewButton = byId('migrate_preview');
    var isRunning = !!(status && status.isActive);
    var isInterrupted = !!(status && (status.isStale || status.recoveryPending));

    confirmation.disabled = startBusy || !reviewedDataset || isRunning || isInterrupted;
    backButton.disabled = startBusy;
    byId('migrate_refresh').disabled = startBusy;
    if (startButton) {
      startButton.disabled = startBusy || !hasSelectedDataset || isRunning || isInterrupted || reviewedDataset !== selectedDatasetValue() || !confirmation.checked;
      if (isRunning) {
        startButton.title = 'A dataset migration is already running.';
      } else if (isInterrupted) {
        startButton.title = 'The previous migration is interrupted. Review the live log/recovery state before starting again.';
      } else if (!hasSelectedDataset) {
        startButton.title = 'Choose a dataset before starting.';
      } else {
        startButton.title = '';
      }
    }

    if (previewButton) {
      previewButton.disabled = !hasSelectedDataset;
      previewButton.title = hasSelectedDataset ? '' : 'Choose a dataset before previewing.';
    }
  }

  function statusMatchesSelectedDataset(status) {
    var statusDataset = status && status.DATASET ? String(status.DATASET) : '';
    var selected = selectedDatasetValue();
    return statusDataset !== '' && selected !== '' && statusDataset === selected;
  }

  function renderSourceNotice(id, message, kind) {
    var el = byId(id);
    if (!el) {
      return;
    }
    if (!message) {
      el.innerHTML = '';
      return;
    }
    el.innerHTML = '<span class="zfsas-chip' + (kind === 'warn' ? ' warn' : '') + '">' + escapeHtml(message) + '</span>';
  }

  function renderFolderSourceNotice(preview, status, usingLiveRows) {
    var activeDataset = status && status.DATASET ? String(status.DATASET) : '';
    var selected = selectedDatasetValue();
    if (usingLiveRows) {
      renderSourceNotice('migrate_folder_source_notice', 'Showing live worker folder state for active dataset ' + activeDataset + '.', '');
      return;
    }
    if (preview && selected !== '') {
      if (activeDataset !== '' && activeDataset !== selected) {
        renderSourceNotice('migrate_folder_source_notice', 'Showing refreshed preview rows for selected dataset ' + selected + '. Selected dataset ' + selected + ' differs from the active migration dataset ' + activeDataset + '.', 'warn');
        return;
      }
      renderSourceNotice('migrate_folder_source_notice', 'Showing refreshed preview rows for selected dataset ' + selected + '.', '');
      return;
    }
    renderSourceNotice('migrate_folder_source_notice', '', '');
  }

  function renderContainerSourceNotice(docker, status, usingLiveRows) {
    var activeDataset = status && status.DATASET ? String(status.DATASET) : '';
    var selected = selectedDatasetValue();
    if (usingLiveRows) {
      if (selected !== '' && activeDataset !== '' && activeDataset !== selected) {
        renderSourceNotice('migrate_container_source_notice', 'Showing live worker container state for active dataset ' + activeDataset + '. Active migration dataset ' + activeDataset + ' differs from the selected dataset ' + selected + '.', 'warn');
        return;
      }
      renderSourceNotice('migrate_container_source_notice', 'Showing live worker container state for active dataset ' + activeDataset + '.', '');
      return;
    }
    if (docker && selected !== '') {
      renderSourceNotice('migrate_container_source_notice', 'Showing Docker preflight for the selected dataset ' + selected + '.', '');
      return;
    }
    renderSourceNotice('migrate_container_source_notice', '', '');
  }

  function populateDatasetSelect(datasets, preferredValue) {
    var el = byId('migrate_dataset');
    if (!el) {
      return;
    }

    var currentValue = preferredValue || el.value || '';
    var html = '<option value="">Select a dataset</option>';
    (datasets || []).forEach(function (row) {
      html += '<option value="' + escapeHtml(row.dataset || '') + '">' + escapeHtml((row.dataset || '') + ' (' + (row.mountpoint || '') + ')') + '</option>';
    });
    el.innerHTML = html;

    if (currentValue !== '') {
      el.value = currentValue;
      if (el.value !== currentValue) {
        el.value = '';
      }
    }
  }

  function renderSummary(status) {
    var state = status && status.STATE ? status.STATE : '';
    var currentMessage = status && status.MESSAGE ? status.MESSAGE : '';
    var currentFolder = status && status.CURRENT_FOLDER ? status.CURRENT_FOLDER : '-';
    var totalFolders = parseInt(status && status.TOTAL_FOLDERS ? status.TOTAL_FOLDERS : '0', 10);
    var completedFolders = parseInt(status && status.COMPLETED_FOLDERS ? status.COMPLETED_FOLDERS : '0', 10);
    if (isNaN(totalFolders)) {
      totalFolders = 0;
    }
    if (isNaN(completedFolders)) {
      completedFolders = 0;
    }

    byId('summary_state').textContent = normalizeStateLabel(state || 'idle');
    byId('summary_dataset').textContent = status && status.DATASET ? status.DATASET : '-';
    byId('summary_folders').textContent = completedFolders + ' / ' + totalFolders;
    byId('summary_step').textContent = status && status.CURRENT_STEP ? normalizeStateLabel(status.CURRENT_STEP) : '-';
    byId('summary_overall_progress').innerHTML = progressHtml(status && status.OVERALL_PERCENT ? status.OVERALL_PERCENT : 0);
    byId('summary_folder_progress').innerHTML = progressHtml(status && status.CURRENT_FOLDER_PERCENT ? status.CURRENT_FOLDER_PERCENT : 0);

    var messageEl = byId('summary_message');
    if (currentMessage) {
      messageEl.style.display = '';
      messageEl.textContent = currentFolder !== '-' && currentMessage.indexOf(currentFolder) === -1 ? (currentFolder + ': ' + currentMessage) : currentMessage;
    } else {
      messageEl.style.display = 'none';
      messageEl.textContent = '';
    }

    var waitingEl = byId('migrate_waiting_notice');
    if (status && status.isStale) {
      waitingEl.innerHTML = '<div class="zfsas-alert zfsas-alert-error">Dataset migrator worker stopped before it finished. Preserve both copies and review the log and recovery checkpoint.</div>';
    } else if (status && status.recoveryPending && !status.isActive) {
      waitingEl.innerHTML = '<div class="zfsas-alert zfsas-alert-error">Migration recovery is pending. Preserve both copies and the checkpoint. Check the migration log before retrying recovery.</div>';
    } else if (status && String(status.WAITING_FOR_SPACE || '0') === '1') {
      waitingEl.innerHTML = '<div class="zfsas-alert zfsas-alert-warn">Free space is too low for <strong>'
        + escapeHtml(status.WAITING_LABEL || 'the current folder')
        + '</strong>. Free up space on the destination pool and the migration will continue automatically. Required: '
        + escapeHtml(formatBytes(status.WAITING_REQUIRED_BYTES || 0))
        + ', available now: '
        + escapeHtml(formatBytes(status.WAITING_AVAILABLE_BYTES || 0))
        + '.</div>';
    } else {
      waitingEl.innerHTML = '';
    }
  }

  function renderFolderRows(preview, status) {
    var el = byId('migrate_folder_rows');
    if (!el) {
      return;
    }

    var useStatusRows = statusMatchesSelectedDataset(status) && (status.isActive || status.isStale) && Array.isArray(status.folders);
    var rows = [];

    if (useStatusRows) {
      rows = status.folders.map(function (row) {
        return {
          name: row.name,
          targetDataset: row.targetDataset,
          sizeBytes: row.sizeBytes,
          state: row.state,
          message: row.message,
          progressPercent: row.progressPercent
        };
      });
    } else if (preview && Array.isArray(preview.folders)) {
      rows = preview.folders.map(function (row) {
        return {
          name: row.name,
          targetDataset: row.targetDataset,
          sizeBytes: row.sizeBytes,
          state: row.state,
          message: row.message,
          progressPercent: row.eligible ? 0 : 100
        };
      });
    }

    renderFolderSourceNotice(preview, status, useStatusRows);

    if (useStatusRows && !rows.length) {
      el.innerHTML = '<tr><td colspan="6" class="zfsas-dm-help">Live worker has not reported folder rows yet.</td></tr>';
      return;
    }

    if (!rows.length) {
      el.innerHTML = '<tr><td colspan="6" class="zfsas-dm-help">No top-level folders to show for the selected dataset.</td></tr>';
      return;
    }

    var html = '';
    rows.forEach(function (row) {
      var state = String(row.state || 'unknown');
      var chipKind = state === 'failed' ? 'error' : ((state === 'eligible' || state === 'complete') ? '' : 'warn');
      html += '<tr>';
      html += '<td><code>' + escapeHtml(row.name || '') + '</code></td>';
      html += '<td><code>' + escapeHtml(row.targetDataset || '') + '</code></td>';
      html += '<td>' + escapeHtml(row.sizeBytes == null ? (state === 'eligible' ? 'Unavailable' : '—') : formatBytes(row.sizeBytes)) + '</td>';
      html += '<td>' + stateChip(normalizeStateLabel(state), chipKind) + '</td>';
      html += '<td>' + progressHtml(row.progressPercent || 0) + '</td>';
      html += '<td>' + escapeHtml(row.message || '') + '</td>';
      html += '</tr>';
    });
    el.innerHTML = html;
  }

  function renderContainerRows(docker, status) {
    var el = byId('migrate_container_rows');
    if (!el) {
      return;
    }

    var html = '';
    var rows = [];
    var useStatusRows = statusMatchesSelectedDataset(status) && (status.isActive || status.isStale) && Array.isArray(status.containers);

    if (useStatusRows) {
      rows = status.containers.map(function (row) {
        return {
          name: row.name,
          restartName: row.restartName,
          restartMax: row.restartMax,
          startState: row.startState,
          note: row.lastError || ((String(row.policyDisabled || '0') === '1') ? 'Restart policy temporarily forced to no during migration.' : '')
        };
      });
    } else if (docker && Array.isArray(docker.runningContainers) && docker.runningContainers.length > 0) {
      rows = docker.runningContainers.map(function (row) {
        return {
          name: row.name,
          restartName: row.restartName,
          restartMax: row.restartMax,
          startState: 'running_before_start',
          mounts: row.mounts,
          note: (row.restartName && row.restartName !== 'no') ? 'Tool will temporarily disable this restart policy while the migration is active.' : 'Will be stopped if it is still running when the migration starts.'
        };
      });
    }

    renderContainerSourceNotice(docker, status, useStatusRows);

    if (useStatusRows && !rows.length) {
      el.innerHTML = '<tr><td colspan="4" class="zfsas-dm-help">Live worker has not reported container rows yet.</td></tr>';
      return;
    }

    if (!rows.length) {
      const message = docker ? 'No running containers use the selected folders.' : 'Container inspection unavailable.';
      el.innerHTML = '<tr><td colspan="4" class="zfsas-dm-help">' + message + '</td></tr>';
      return;
    }

    rows.forEach(function (row) {
      var policy = row.restartName || 'no';
      if (policy === 'on-failure' && row.restartMax && row.restartMax !== '0') {
        policy += ':' + row.restartMax;
      }
      var state = String(row.startState || 'idle');
      var kind = (state === 'failed' || state === 'retry_failed') ? 'error' : ((state === 'running_before_start' || state === 'retry_pending') ? 'warn' : '');
      html += '<tr>';
      html += '<td><code>' + escapeHtml(row.name || '') + '</code></td>';
      html += '<td>' + stateChip(policy, policy === 'no' ? '' : 'warn') + '</td>';
      html += '<td>' + stateChip(normalizeStateLabel(state), kind) + '</td>';
      html += '<td>' + escapeHtml(row.note || '');
      if (Array.isArray(row.mounts)) {
        row.mounts.forEach(function (mount) { html += '<br><code>' + escapeHtml(mount) + '</code>'; });
      }
      html += '</td>';
      html += '</tr>';
    });
    el.innerHTML = html;
  }

  function renderLog(lines) {
    var el = byId('migrate_log');
    if (!el) {
      return;
    }
    if (!Array.isArray(lines) || lines.length === 0) {
      el.textContent = 'No log output yet.';
      return;
    }
    el.textContent = lines.join('\n');
  }

  let statusBusy = false;
  let pendingInspection = false;
  let statusGeneration = 0;

  async function refreshStatus(inspect = false) {
    if (inspect) {
      pendingInspection = true;
      invalidateReview();
      updateMigrationControls(lastStatus, selectedDatasetValue() !== '');
    }
    if (statusBusy || startBusy || document.hidden) return;
    inspect = pendingInspection;
    pendingInspection = false;
    statusBusy = true;
    const generation = statusGeneration;
    const dataset = selectedDatasetValue();
    const query = new URLSearchParams({dataset});
    if (!inspect) query.set('mode', 'runtime');
    try {
      const payload = await ZfsasRequests.request('migration-status', statusUrl + '?' + query, null, 20000);
      if (generation !== statusGeneration || dataset !== selectedDatasetValue()) return;
      const status = payload.status;
      if (!status || typeof status !== 'object') throw new Error('Missing worker status.');
      const blocked = status.isActive || status.isStale || status.recoveryPending;
      const previous = lastStatus;
      lastStatus = status;
      if (inspect && Array.isArray(payload.datasets)) {
        populateDatasetSelect(payload.datasets, dataset || status.DATASET || '');
      }
      if (blocked || previous.isActive) invalidateReview();
      const issue = payload.datasetError || payload.previewError || payload.docker?.error;
      if (inspect) {
        renderFeedback(issue || '', 'error');
        if (!blocked && dataset && dataset === selectedDatasetValue() && payload.preview?.folders) {
          lastPreview = payload.preview;
          lastDocker = payload.docker;
          if (!issue && lastPreview.eligibleCount > 0 && lastPreview.review && Array.isArray(lastDocker?.runningContainers)) {
            reviewedDataset = dataset;
          } else if (!issue) {
            renderFeedback('No eligible folders are available. Review the folder list and preview again.', 'warn');
          }
        }
      }
      renderSummary(status);
      renderFolderRows(lastPreview, status);
      renderContainerRows(lastDocker, status);
      renderLog(payload.logTail || []);
      updateMigrationControls(status, selectedDatasetValue() !== '');

      if (blocked || previous.isActive || step === 'monitor') {
        showStep('monitor');
      } else if (inspect && lastPreview) {
        showStep('review', true);
      } else if (inspect && !dataset && status.STATE === 'failed') {
        showStep('monitor');
      }

      if (status.isStale) {
        renderPageStatus('Dataset migrator worker stopped before it finished.', true);
      } else if (status && status.isActive && String(status.WAITING_FOR_SPACE || '0') === '1') {
        renderPageStatus('Dataset migration is waiting for free space before touching the next folder.', false);
      } else if (status.isActive) {
        renderPageStatus('Dataset migration is running in the background.', false);
      } else if (status.recoveryPending) {
        renderPageStatus('Migration recovery is pending. Inspect the worker log.', true);
      } else if (step === 'monitor') {
        renderPageStatus(status.MESSAGE || 'Check the latest worker status and log.', status.STATE === 'failed');
      } else if (step === 'review') {
        renderPageStatus(reviewedDataset ? 'Review the selected folders and containers.' : 'Migration cannot start from this preview.', !reviewedDataset);
      } else {
        renderPageStatus('Select a dataset and preview its folders.', false);
      }
    } catch (error) {
      if (generation === statusGeneration) {
        renderPageStatus('Dataset migrator refresh failed. ' + error.message, true);
      }
    } finally {
      statusBusy = false;
      if (generation !== statusGeneration || pendingInspection) refreshStatus();
    }
  }

  function resetSelection() {
    statusGeneration++;
    pendingInspection = false;
    invalidateReview();
    renderFeedback('', '');
    updateMigrationControls(lastStatus, selectedDatasetValue() !== '');
    showStep('selection', true);
    refreshStatus();
  }

  confirmation.addEventListener('change', () => updateMigrationControls(lastStatus, selectedDatasetValue() !== ''));
  datasetSelect.addEventListener('change', resetSelection);
  backButton.addEventListener('click', resetSelection);
  byId('migrate_refresh').addEventListener('click', () => refreshStatus(
    step === 'review' || (step === 'selection' && !selectedDatasetValue())
  ));
  var previewButton = byId('migrate_preview');
  previewButton.addEventListener('click', function () {
    renderPageStatus('Previewing top-level folders...', false);
    refreshStatus(true);
  });

  startButton.addEventListener('click', async () => {
    const dataset = selectedDatasetValue();
    if (step !== 'review' || startBusy || !dataset || reviewedDataset !== dataset || !confirmation.checked ||
        lastStatus.isActive || lastStatus.isStale || lastStatus.recoveryPending) return;
    startBusy = true;
    statusGeneration++;
    updateMigrationControls(lastStatus, true);
    renderPageStatus('Starting dataset migration...', false);
    renderFeedback('', '');
    try {
      const payload = await ZfsasRequests.request('migration-start', actionUrl,
        {action: 'start', dataset: dataset, review: lastPreview.review}, 45000);
      renderFeedback(payload.message || 'Dataset migration started.', 'info');
      showStep('monitor', true);
    } catch (error) {
      renderFeedback(error.message + ' Check worker status before previewing again.', 'error');
      showStep('monitor', true);
    } finally {
      invalidateReview();
      startBusy = false;
      updateMigrationControls(lastStatus, true);
      refreshStatus();
    }
  });

  refreshStatus(true);
  window.setInterval(refreshStatus, 10000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshStatus(); });
})();
