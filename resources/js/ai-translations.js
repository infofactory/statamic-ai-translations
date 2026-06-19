Statamic.$callbacks.add('reloadPage', function () {
  window.location.reload();
});

// Shown when the action is triggered but a translation for that entry is
// already running (the server-side lock rejected a duplicate).
Statamic.$callbacks.add('translationBusy', function () {
  Statamic.$toast.info('Una traduzione è già in corso per questa voce.');
});

// Polls the translation status endpoint until the queued job is done, showing
// a live progress count, then reloads so the translated content shows up.
Statamic.$callbacks.add('pollTranslation', function (statusUrl) {
  // Use $toasted directly (not $toast) so we get a toast instance we can keep
  // updating in place instead of stacking new toasts.
  const toast =
    Statamic.$toasted && Statamic.$toasted.show
      ? Statamic.$toasted.show('Traduzione in corso…', {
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
        ? 'Traduzione in corso… ' + done + ' campi'
        : 'Traduzione in corso…';
    }

    const pct = Math.min(100, Math.round((done / total) * 100));
    let label =
      'Traduzione in corso… ' +
      progressBar(pct) +
      ' ' +
      pct +
      '% · ' +
      done +
      ' di ' +
      total +
      ' campi';

    // Multiple entries → also show which entry we're on.
    if (typeof data.total === 'number' && data.total > 1) {
      label += ' (voce ' + (data.done || 0) + '/' + data.total + ')';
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
            Statamic.$toast.error(
              'Traduzione completata con ' +
                data.failed_entries +
                (data.failed_entries === 1 ? ' voce fallita' : ' voci fallite') +
                (data.message ? ': ' + data.message : '')
            );
            setTimeout(function () {
              window.location.reload();
            }, 4000);
            return;
          }

          Statamic.$toast.success('Traduzione completata');
          window.location.reload();
          return;
        }

        if (data.status === 'failed') {
          close();
          Statamic.$toast.error('Traduzione fallita: ' + (data.message || ''));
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
