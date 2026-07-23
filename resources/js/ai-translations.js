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
  // Use $toasted directly (not $toast) so we get a toast instance we can keep
  // updating in place instead of stacking new toasts.
  const toast =
    Statamic.$toasted && Statamic.$toasted.show
      ? Statamic.$toasted.show(__('statamic-ai-translations::cp.toast.in_progress'), {
          theme: 'statamic',
          position: 'bottom-left',
          duration: null,
        })
      : null;

  // Give the text some breathing room: the statamic theme leaves it flush
  // against the left/right edges. Set inline so we don't need a CSS asset.
  if (toast && toast.el && toast.el.style) {
    toast.el.style.padding = '0.75rem 1rem';
  }

  const close = function () {
    if (toast && typeof toast.goAway === 'function') toast.goAway(0);
  };

  // Textual progress bar (████████░░░░░░░░) built from block glyphs so it
  // renders in a plain-text toast without needing any icon font.
  const progressBar = function (pct) {
    const cells = 16;
    const filled = Math.round((pct / 100) * cells);
    return '█'.repeat(filled) + '░'.repeat(cells - filled);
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
      bar: progressBar(pct),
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

        // pending / running → update the live progress label
        if (toast && typeof toast.text === 'function') {
          toast.text(progressLabel(data));
        }

        setTimeout(poll, 3000);
      })
      .catch(function () {
        // Transient error (e.g. network): retry a bit later.
        setTimeout(poll, 5000);
      });
  };

  setTimeout(poll, 3000);
});
