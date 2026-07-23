Statamic.$callbacks.add('reloadPage', function () {
  window.location.reload();
});

// Shown when the action is triggered but a translation for that entry is
// already running (the server-side lock rejected a duplicate).
Statamic.$callbacks.add('translationBusy', function () {
  Statamic.$toast.info(__('statamic-ai-translations::cp.toast.busy'));
});

// Polls the translation status endpoint until the queued job is done, showing
// a live progress count, then reloads so the translated content shows up.
Statamic.$callbacks.add('pollTranslation', function (statusUrl) {
  const buildToastHtml = function (label, pct) {
    const indeterminate = pct === null;
    const barClass =
      'ai-translations-toast__bar' +
      (indeterminate ? ' is-indeterminate' : '');
    const barStyle = indeterminate ? '' : ' style="--progress: ' + pct + '%"';

    return (
      '<div class="ai-translations-toast__content">' +
      '<div class="ai-translations-toast__label"></div>' +
      '<div class="' +
      barClass +
      '"' +
      barStyle +
      '></div>' +
      '</div>'
    );
  };

  // Use $toasted directly (not $toast) so we get a toast instance we can keep
  // updating in place instead of stacking new toasts.
  const toast =
    Statamic.$toasted && Statamic.$toasted.show
      ? Statamic.$toasted.show(buildToastHtml('', null), {
          theme: 'statamic',
          position: 'bottom-left',
          duration: null,
          className: 'ai-translations-toast',
        })
      : null;

  // Set the initial label via textContent so we don't need to escape HTML.
  if (toast && toast.el) {
    const labelEl = toast.el.querySelector('.ai-translations-toast__label');
    if (labelEl) {
      labelEl.textContent = __('statamic-ai-translations::cp.toast.in_progress');
    }
  }

  const close = function () {
    if (toast && typeof toast.goAway === 'function') toast.goAway(0);
  };

  const progressLabel = function (data) {
    const done = typeof data.segments === 'number' ? data.segments : 0;
    const total =
      typeof data.total_segments === 'number' ? data.total_segments : 0;

    // Total not known yet (the job is still counting) → indeterminate label.
    if (total <= 0) {
      return done > 0
        ? __('statamic-ai-translations::cp.toast.in_progress_fields', { done: done })
        : __('statamic-ai-translations::cp.toast.in_progress');
    }

    const pct = Math.min(100, Math.round((done / total) * 100));
    let label = __('statamic-ai-translations::cp.toast.in_progress_pct', {
      pct: pct,
      done: done,
      total: total,
    });

    // Multiple entries → also show which entry we're on.
    if (typeof data.total === 'number' && data.total > 1) {
      label += __('statamic-ai-translations::cp.toast.entry_progress', {
        done: data.done || 0,
        total: data.total,
      });
    }

    return label;
  };

  // Update label + bar in place so the toast close action is preserved
  // (toast.text() would wipe the whole node via innerHTML).
  const updateToast = function (data) {
    if (!toast || !toast.el) return;

    const labelEl = toast.el.querySelector('.ai-translations-toast__label');
    const barEl = toast.el.querySelector('.ai-translations-toast__bar');
    if (!labelEl || !barEl) return;

    const done = typeof data.segments === 'number' ? data.segments : 0;
    const total =
      typeof data.total_segments === 'number' ? data.total_segments : 0;

    labelEl.textContent = progressLabel(data);

    if (total <= 0) {
      barEl.classList.add('is-indeterminate');
      barEl.style.removeProperty('--progress');
      return;
    }

    const pct = Math.min(100, Math.round((done / total) * 100));
    barEl.classList.remove('is-indeterminate');
    barEl.style.setProperty('--progress', pct + '%');
  };

  const poll = function () {
    Statamic.$axios
      .get(statusUrl)
      .then(function (response) {
        const data = response.data || {};

        if (data.status === 'done') {
          close();

          // Some entries failed but others were translated: warn, then give
          // the user a moment to read the toast before reloading.
          if (data.failed_entries > 0) {
            let message = __n(
              'statamic-ai-translations::cp.toast.completed_with_failures',
              data.failed_entries
            );
            if (data.message) {
              message += ': ' + data.message;
            }
            Statamic.$toast.error(message);
            setTimeout(function () {
              window.location.reload();
            }, 4000);
            return;
          }

          Statamic.$toast.success(__('statamic-ai-translations::cp.toast.completed'));
          window.location.reload();
          return;
        }

        if (data.status === 'failed') {
          close();
          Statamic.$toast.error(
            __('statamic-ai-translations::cp.toast.failed', {
              message: data.message || '',
            })
          );
          return;
        }

        // pending / running → update the live progress label + bar
        updateToast(data);

        setTimeout(poll, 3000);
      })
      .catch(function () {
        // Transient error (e.g. network): retry a bit later.
        setTimeout(poll, 5000);
      });
  };

  setTimeout(poll, 3000);
});
