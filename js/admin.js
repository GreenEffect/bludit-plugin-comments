/* bl-plugin-comments — admin.js */
(function () {
  'use strict';
  var adminRoot = document.getElementById('blc-admin-root');
  var csrfToken = (adminRoot && adminRoot.dataset.csrfToken) || '';
  var adminPerPage = parseInt((adminRoot && adminRoot.dataset.perPage) || '', 10);
  if (!(adminPerPage > 0)) {
    adminPerPage = 10;
  }
  // Valeurs par defaut (anglais), remplacees par le bloc JSON #blc-i18n emis par le plugin.
  var I18N = {
    enabled: 'Enabled',
    disabled: 'Disabled',
    errorAction: 'Error while processing action. Please try again.',
    savingError: 'Error',
    savingNetworkError: 'Network error',
    smtpTestRunning: 'SMTP test in progress...',
    confirmDelete: 'Confirm deletion?',
    paginationModeration: 'Moderation pagination',
    paginationPages: 'Pages pagination',
    bulkConfirmEnable: 'Enable comments on {count} page(s)?',
    bulkConfirmDisable: 'Disable comments on {count} page(s)?'
  };
  var i18nNode = document.getElementById('blc-i18n');
  if (i18nNode) {
    try {
      var i18nData = JSON.parse(i18nNode.textContent);
      Object.keys(I18N).forEach(function (key) {
        if (i18nData && typeof i18nData[key] === 'string' && i18nData[key] !== '') {
          I18N[key] = i18nData[key];
        }
      });
    } catch (e) {}
  }

  /* ═══════════════════════════════════════════════
     TABS
  ══════════════════════════════════════════════════ */
  var tabs    = document.querySelectorAll('.blc-tab');
  var panels  = document.querySelectorAll('.blc-tab-content');

  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      var target = this.dataset.tab;

      tabs.forEach(function (t) {
        t.classList.remove('active');
        t.setAttribute('aria-selected', 'false');
      });
      panels.forEach(function (p) {
        p.classList.remove('active');
      });

      this.classList.add('active');
      this.setAttribute('aria-selected', 'true');
      var panel = document.getElementById('blc-tab-' + target);
      if (panel) panel.classList.add('active');

      // Mettre à jour le hash sans scroll
      try {
        history.replaceState(null, '', window.location.pathname + window.location.search + '#tab-' + target);
      } catch (e) {}
    });
  });

  // Pagination cote client. Retourne un controleur dont setItems() permet de
  // paginer un sous-ensemble (resultats de recherche) : les autres elements sont masques.
  function createPagination(options) {
    var container = options.container;
    var allItems = (options.items || []).slice();
    var items = allItems;
    var perPage = options.perPage;
    var windowSize = options.windowSize || 5;
    var renderItem = options.renderItem;
    var onPageChange = options.onPageChange || function () {};

    if (!container || typeof renderItem !== 'function') {
      return null;
    }

    var totalPages = 1;
    var currentPage = 1;
    var nav = document.createElement('nav');
    nav.className = 'blc-pagination';
    nav.setAttribute('aria-label', options.ariaLabel || 'Pagination');
    container.appendChild(nav);

    function renderControls() {
      nav.innerHTML = '';
      if (totalPages <= 1) {
        nav.style.display = 'none';
        return;
      }
      nav.style.display = '';

      var prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'blc-pagination__btn blc-pagination__btn--nav';
      prevBtn.textContent = '‹';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) {
          goToPage(currentPage - 1);
        }
      });
      nav.appendChild(prevBtn);

      var start = Math.floor((currentPage - 1) / windowSize) * windowSize + 1;
      var end = Math.min(totalPages, start + windowSize - 1);

      for (var p = start; p <= end; p++) {
        var pageBtn = document.createElement('button');
        pageBtn.type = 'button';
        pageBtn.className = 'blc-pagination__btn' + (p === currentPage ? ' is-active' : '');
        pageBtn.textContent = String(p);
        pageBtn.setAttribute('aria-current', p === currentPage ? 'page' : 'false');
        (function (pageNumber) {
          pageBtn.addEventListener('click', function () { goToPage(pageNumber); });
        })(p);
        nav.appendChild(pageBtn);
      }

      var nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'blc-pagination__btn blc-pagination__btn--nav';
      nextBtn.textContent = '›';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) {
          goToPage(currentPage + 1);
        }
      });
      nav.appendChild(nextBtn);
    }

    // notify = false lors d'un filtrage : pas d'ouverture automatique de bloc a chaque frappe.
    function renderPage(notify) {
      var startIndex = (currentPage - 1) * perPage;
      var visible = items.slice(startIndex, startIndex + perPage);
      allItems.forEach(function (item) {
        renderItem(item, visible.indexOf(item) !== -1);
      });
      renderControls();
      // Comme avant : onPageChange seulement quand la liste est paginee.
      if (notify && totalPages > 1) {
        onPageChange(currentPage);
      }
    }

    function goToPage(page) {
      currentPage = Math.max(1, Math.min(totalPages, page));
      renderPage(true);
    }

    function setItems(newItems, notify) {
      items = newItems;
      currentPage = 1;
      totalPages = Math.max(1, Math.ceil(items.length / perPage));
      renderPage(notify);
    }

    setItems(allItems, true);

    return { setItems: setItems };
  }

  /* ═══════════════════════════════════════════════
     RECHERCHE (onglets Modération et Pages)
  ══════════════════════════════════════════════════ */
  // Insensible a la casse et aux accents ; apostrophe typographique = apostrophe droite.
  function normalizeSearch(value) {
    var s = String(value || '');
    if (typeof s.normalize === 'function') {
      s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }
    return s.replace(/[\u2018\u2019]/g, "'").toLowerCase();
  }

  // Retourne une fonction donnant les elements correspondant a la recherche courante.
  function setupSearch(scope, items, pagination) {
    var matched = items;
    var getMatched = function () { return matched; };
    var input = document.querySelector('.blc-search__input[data-search-scope="' + scope + '"]');
    if (!input || !pagination) {
      return getMatched;
    }
    var emptyMsg = document.querySelector('[data-search-empty="' + scope + '"]');
    var haystacks = items.map(function (item) {
      return normalizeSearch(item.getAttribute('data-search'));
    });

    function apply() {
      var terms = normalizeSearch(input.value).split(/\s+/).filter(Boolean);
      matched = items.filter(function (item, index) {
        return terms.every(function (term) {
          return haystacks[index].indexOf(term) !== -1;
        });
      });
      pagination.setItems(matched, false);
      if (emptyMsg) {
        emptyMsg.hidden = matched.length !== 0;
      }
    }

    input.addEventListener('input', apply);
    // Le panneau est dans le formulaire des reglages Bludit : Entree ne doit pas l'envoyer.
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
      }
    });
    return getMatched;
  }

  /* ═══════════════════════════════════════════════
     ACCORDION PAGE BLOCKS
  ══════════════════════════════════════════════════ */
  document.querySelectorAll('.blc-page-block__header').forEach(function (header) {
    header.addEventListener('click', function () {
      var targetId = this.dataset.toggle;
      var body = document.getElementById(targetId);
      if (!body) return;

      var isOpen = body.classList.contains('open');
      body.classList.toggle('open');

      var chevron = this.querySelector('.blc-chevron');
      if (chevron) {
        chevron.style.transform = isOpen ? '' : 'rotate(180deg)';
      }
    });
  });

  function openFirstVisiblePendingBlock() {
    var pendingBadges = document.querySelectorAll('.blc-badge--pending');
    for (var i = 0; i < pendingBadges.length; i++) {
      var badge = pendingBadges[i];
      var block = badge.closest('.blc-page-block');
      if (!block || block.dataset.autoOpened === '1') continue;
      if (block.style.display === 'none') continue;
      var header = block.querySelector('.blc-page-block__header');
      if (header) {
        header.click();
        block.dataset.autoOpened = '1';
      }
      break;
    }
  }

  // Pagination onglet Modération (nombre de blocs par page réglable)
  var moderationPanel = document.getElementById('blc-tab-moderation');
  if (moderationPanel) {
    var moderationBlocks = Array.prototype.slice.call(
      moderationPanel.querySelectorAll('.blc-page-block')
    );
    var moderationPagination = createPagination({
      container: moderationPanel,
      items: moderationBlocks,
      perPage: adminPerPage,
      windowSize: 5,
      ariaLabel: I18N.paginationModeration,
      renderItem: function (item, visible) {
        item.style.display = visible ? '' : 'none';
      },
      onPageChange: function () {
        openFirstVisiblePendingBlock();
      }
    });
    setupSearch('moderation', moderationBlocks, moderationPagination);
  }

  // Pagination onglet Pages (nombre de lignes par page réglable)
  var pagesPanel = document.getElementById('blc-tab-pages');
  if (pagesPanel) {
    var pagesTable = pagesPanel.querySelector('.blc-pages-table');
    if (pagesTable) {
      var pageRows = Array.prototype.slice.call(
        pagesTable.querySelectorAll('.blc-pages-row')
      );
      var pagesPagination = createPagination({
        container: pagesPanel,
        items: pageRows,
        perPage: adminPerPage,
        windowSize: 5,
        ariaLabel: I18N.paginationPages,
        renderItem: function (item, visible) {
          item.style.display = visible ? '' : 'none';
        }
      });
      var getMatchedPageRows = setupSearch('pages', pageRows, pagesPagination);
      setupBulkToggle(getMatchedPageRows);
    }
  }

  /* ═══════════════════════════════════════════════
     ACTIVATION EN MASSE (onglet Pages)
     S'applique aux lignes correspondant a la recherche (toutes si champ vide).
  ══════════════════════════════════════════════════ */
  function setupBulkToggle(getRows) {
    var buttons = Array.prototype.slice.call(document.querySelectorAll('.blc-bulk-toggle__btn'));
    buttons.forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        var enabled = btn.getAttribute('data-bulk-enabled') === '1';
        var inputs = getRows().map(function (row) {
          return row.querySelector('.blc-page-toggle');
        }).filter(Boolean);
        if (!inputs.length) return;

        var message = (enabled ? I18N.bulkConfirmEnable : I18N.bulkConfirmDisable)
          .replace('{count}', String(inputs.length));
        if (!confirm(message)) return;

        var fd = new FormData();
        fd.append('bl_toggle_comments_bulk', '1');
        fd.append('enabled', enabled ? '1' : '0');
        fd.append('csrf_token', csrfToken);
        inputs.forEach(function (input) {
          fd.append('page_keys[]', input.dataset.pageKey);
        });

        buttons.forEach(function (b) { b.disabled = true; });
        fetch(window.location.href, {
          method: 'POST',
          body: fd,
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function (r) {
          if (!r.ok) {
            throw new Error('HTTP ' + r.status);
          }
          return r.json();
        })
        .then(function (data) {
          if (!data || !data.ok) {
            throw new Error('bulk');
          }
          inputs.forEach(function (input) {
            input.checked = enabled;
            var statusEl = input.closest('.blc-toggle').querySelector('.blc-toggle__status');
            if (statusEl) statusEl.textContent = enabled ? I18N.enabled : I18N.disabled;
          });
        })
        .catch(function () {
          alert(I18N.errorAction);
        })
        .finally(function () {
          buttons.forEach(function (b) { b.disabled = false; });
        });
      });
    });
  }

  /* ═══════════════════════════════════════════════
     ACTIONS DE MODÉRATION (approve / delete)
  ══════════════════════════════════════════════════ */
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.blc-action-btn');
    if (!btn) return;

    e.preventDefault();
    e.stopPropagation();

    var action    = btn.dataset.action;
    var pageKey   = btn.dataset.pageKey;
    var commentId = btn.dataset.commentId || '';

    // Confirmation pour suppressions
    var confirmMsg = btn.dataset.confirm
      || (action.indexOf('delete') !== -1 || action.indexOf('clear') !== -1
          ? I18N.confirmDelete
          : null);

    if (confirmMsg && !confirm(confirmMsg)) return;

    // Désactiver le bouton pendant la requête
    btn.disabled = true;
    btn.style.opacity = '.6';

    var fd = new FormData();
    fd.append('bl_comment_action', action);
    fd.append('page_key',   pageKey);
    fd.append('comment_id', commentId);
    fd.append('csrf_token', csrfToken);

    fetch(window.location.href, {
      method: 'POST',
      body: fd,
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (r) {
        if (r.ok) {
          window.location.reload();
        } else {
          alert(I18N.errorAction);
          btn.disabled = false;
          btn.style.opacity = '';
        }
      })
      .catch(function () {
        // Fallback — recharge la page
        window.location.reload();
      });
  });

  /* ═══════════════════════════════════════════════
     TOGGLE PAGES (onglet Pages)
  ══════════════════════════════════════════════════ */
  document.querySelectorAll('.blc-page-toggle').forEach(function (input) {
    input.addEventListener('change', function () {
      var pageKey = this.dataset.pageKey;
      var enabled = this.checked;
      var toggleInput = this;

      var statusEl = this.closest('.blc-toggle').querySelector('.blc-toggle__status');
      if (statusEl) statusEl.textContent = enabled ? I18N.enabled : I18N.disabled;

      var fd = new FormData();
      fd.append('bl_toggle_comments', '1');
      fd.append('page_key', pageKey);
      fd.append('enabled',  enabled ? '1' : '0');
      fd.append('csrf_token', csrfToken);

      fetch(window.location.href, {
        method:  'POST',
        body:    fd,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      })
      .then(function (r) {
        if (!r.ok) {
          throw new Error('HTTP ' + r.status);
        }
        return r.json();
      })
      .then(function (data) {
        if (!data.ok) {
          // Rollback
          toggleInput.checked = !enabled;
          if (statusEl) statusEl.textContent = !enabled ? I18N.enabled : I18N.disabled;
        }
      })
      .catch(function () {
        // Rollback visible en cas d'erreur serveur/réseau
        toggleInput.checked = !enabled;
        if (statusEl) statusEl.textContent = !enabled ? I18N.enabled : I18N.disabled;
      });
    });
  });

  /* ═══════════════════════════════════════════════
     TEST SMTP (onglet Réglages)
  ══════════════════════════════════════════════════ */
  var smtpTestBtn = document.getElementById('blc-smtp-test-btn');
  var smtpTestResult = document.getElementById('blc-smtp-test-result');

  if (smtpTestBtn) {
    smtpTestBtn.addEventListener('click', function () {
      var smtpEnabled = document.querySelector('input[name="smtpEnabled"][type="checkbox"]');
      var smtpHost = document.querySelector('input[name="smtpHost"]');
      var smtpPort = document.querySelector('input[name="smtpPort"]');
      var smtpEncryption = document.querySelector('select[name="smtpEncryption"]');
      var smtpAuth = document.querySelector('input[name="smtpAuth"][type="checkbox"]');
      var smtpUsername = document.querySelector('input[name="smtpUsername"]');
      var smtpPassword = document.querySelector('input[name="smtpPassword"]');

      var fd = new FormData();
      fd.append('bl_comment_action', 'test_smtp');
      fd.append('csrf_token', csrfToken);
      fd.append('smtpEnabled', smtpEnabled && smtpEnabled.checked ? '1' : '0');
      fd.append('smtpHost', smtpHost ? smtpHost.value : '');
      fd.append('smtpPort', smtpPort ? smtpPort.value : '');
      fd.append('smtpEncryption', smtpEncryption ? smtpEncryption.value : 'tls');
      fd.append('smtpAuth', smtpAuth && smtpAuth.checked ? '1' : '0');
      fd.append('smtpUsername', smtpUsername ? smtpUsername.value : '');
      fd.append('smtpPassword', smtpPassword ? smtpPassword.value : '');

      var originalText = smtpTestBtn.textContent;
      smtpTestBtn.disabled = true;

      if (smtpTestResult) {
        smtpTestResult.textContent = I18N.smtpTestRunning;
        smtpTestResult.style.color = '';
      }

      fetch(window.location.href, {
        method: 'POST',
        body: fd,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      })
      .then(function (r) {
        if (!r.ok) {
          throw new Error('HTTP ' + r.status);
        }
        return r.json();
      })
      .then(function (data) {
        if (!smtpTestResult) return;
        smtpTestResult.textContent = data && data.message ? data.message : I18N.savingError;
        smtpTestResult.style.color = data && data.ok ? '#1f7a1f' : '#a31d1d';
      })
      .catch(function () {
        if (!smtpTestResult) return;
        smtpTestResult.textContent = I18N.savingNetworkError;
        smtpTestResult.style.color = '#a31d1d';
      })
      .finally(function () {
        smtpTestBtn.disabled = false;
        smtpTestBtn.textContent = originalText;
      });
    });
  }

})();
