</main>

<?php if (empty($embeddedLeadEditor)): ?>
<footer class="app-footer">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
        <div class="d-flex align-items-center gap-2">
            <span>&copy; <?= date('Y') ?> CallNow CRM &middot; Sangam Mahale</span>
            <span class="text-muted">&bull;</span>
            <span class="badge bg-purple">Dashboard UI</span>
        </div>
        <div class="d-flex align-items-center gap-3">
            <span class="text-muted small">System Operational</span>
            <span class="badge bg-primary">v5.00</span>
        </div>
    </div>
</footer>
<?php endif; ?>
</div>
</div>

<!-- Global Omni-Search / Command Palette Modal (Cmd+K) -->
<div class="modal fade" id="omniSearchModal" tabindex="-1" aria-labelledby="omniSearchModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
            <div class="modal-header border-bottom p-3">
                <h2 class="visually-hidden" id="omniSearchModalLabel">Quick Search</h2>
                <div class="input-group">
                    <span class="input-group-text bg-transparent border-0 text-muted"><i class="bi bi-search fs-5" aria-hidden="true"></i></span>
                    <label for="omniSearchInput" class="visually-hidden">Search pages and quick navigation</label>
                    <input type="text" class="form-control border-0 shadow-none fs-6" id="omniSearchInput" placeholder="Type to search pages or jump to a module..." autocomplete="off">
                    <button type="button" class="btn btn-sm btn-ghost" data-bs-dismiss="modal" aria-label="Close quick search"><kbd class="bg-light text-muted border px-1 font-mono">Esc</kbd></button>
                </div>
            </div>
            <div class="modal-body p-0" style="max-height:420px; overflow-y:auto;" id="omniSearchResults">
                <div class="p-3">
                    <div class="text-uppercase text-muted fw-bold" style="font-size:0.6875rem; letter-spacing:0.06em; margin-bottom:0.5rem;">Quick Navigation</div>
                    <div class="list-group list-group-flush gap-1">
                        <a href="<?= url('modules/leads/lead_pipeline.php') ?>" class="list-group-item list-group-item-action border-0 rounded px-2 py-2 d-flex align-items-center gap-3">
                            <span class="metric-card-icon sm bg-primary text-white"><i class="bi bi-kanban"></i></span>
                            <div>
                                <div class="fw-semibold text-dark">Pipeline Board</div>
                                <div class="text-muted small">Manage lead pipeline stages</div>
                            </div>
                        </a>
                        <a href="<?= url('modules/leads/lead_list.php') ?>" class="list-group-item list-group-item-action border-0 rounded px-2 py-2 d-flex align-items-center gap-3">
                            <span class="metric-card-icon sm bg-info text-white"><i class="bi bi-person-lines-fill"></i></span>
                            <div>
                                <div class="fw-semibold text-dark">Leads Register</div>
                                <div class="text-muted small">Search and filter converted & active leads</div>
                            </div>
                        </a>
                        <a href="<?= url('modules/database/data_management_main.php') ?>" class="list-group-item list-group-item-action border-0 rounded px-2 py-2 d-flex align-items-center gap-3">
                            <span class="metric-card-icon sm bg-success text-white"><i class="bi bi-database"></i></span>
                            <div>
                                <div class="fw-semibold text-dark">Main Customer Database</div>
                                <div class="text-muted small">Full customer database records and call histories</div>
                            </div>
                        </a>
                        <a href="<?= url('modules/logs/Reports.php') ?>" class="list-group-item list-group-item-action border-0 rounded px-2 py-2 d-flex align-items-center gap-3">
                            <span class="metric-card-icon sm bg-warning text-dark"><i class="bi bi-graph-up"></i></span>
                            <div>
                                <div class="fw-semibold text-dark">Performance Reports</div>
                                <div class="text-muted small">Telecalling dispositions, connect rates, and agent analytics</div>
                            </div>
                        </a>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-top bg-subtle p-2 d-flex justify-content-between text-muted small">
                <span>Navigate: <kbd class="bg-white border font-mono">↑</kbd> <kbd class="bg-white border font-mono">↓</kbd></span>
                <span>Select: <kbd class="bg-white border font-mono">↵</kbd></span>
                <span>Close: <kbd class="bg-white border font-mono">Esc</kbd></span>
            </div>
        </div>
    </div>
</div>

<script src="<?= vnd('js/bootstrap.bundle.min.js') ?>"></script>
<?php
if (empty($_SESSION['plan_validity_modal_shown']) && isset($link) && $link instanceof mysqli && function_exists('getAccountPlanStatus')) {
    $_SESSION['plan_validity_modal_shown'] = true;
    $pvStatus = getAccountPlanStatus($link);
    $pvPlanName = htmlspecialchars((string)($pvStatus['plan_name'] ?? 'Starter'), ENT_QUOTES, 'UTF-8');
    $pvDays = $pvStatus['days_remaining'] ?? null;
    $pvExpiresAt = $pvStatus['expires_at'] ?? null;
    $pvIsExpired = !empty($pvStatus['is_expired']);
    $pvIsWarning = !$pvIsExpired && $pvDays !== null && (int)$pvDays <= 7;

    if ($pvIsExpired) {
        $pvHeaderBg = 'linear-gradient(135deg, #DC2626 0%, #E11D48 100%)';
        $pvAccentSoft = '#FEF2F2';
        $pvAccentBorder = '#FECACA';
        $pvAccentText = '#B91C1C';
        $pvIcon = 'bi-x-octagon-fill';
        $pvHeadline = 'Plan Expired';
        $pvSubtext = 'Your subscription validity has ended.';
        $pvBtnClass = 'btn-danger';
    } elseif ($pvIsWarning) {
        $pvHeaderBg = 'linear-gradient(135deg, #D97706 0%, #F59E0B 100%)';
        $pvAccentSoft = '#FFFBEB';
        $pvAccentBorder = '#FDE68A';
        $pvAccentText = '#B45309';
        $pvIcon = 'bi-exclamation-triangle-fill';
        $pvHeadline = ((int)$pvDays === 0) ? 'Expires Today' : ((int)$pvDays . ' day(s) remaining');
        $pvSubtext = 'Your plan is nearing expiration. Please renew soon.';
        $pvBtnClass = 'btn-warning text-dark';
    } else {
        $pvHeaderBg = 'linear-gradient(135deg, #5B21B6 0%, #6D45F9 55%, #0090DF 100%)';
        $pvAccentSoft = '#F5F3FF';
        $pvAccentBorder = '#DDD6FE';
        $pvAccentText = '#5B21B6';
        $pvIcon = 'bi-shield-check';
        $pvHeadline = ($pvDays === null) ? 'Lifetime Validity' : ((int)$pvDays . ' day(s) remaining');
        $pvSubtext = 'Your CRM workspace subscription is active and operational.';
        $pvBtnClass = 'btn-primary';
    }
    $pvExpiryLabel = ($pvExpiresAt !== null && $pvExpiresAt !== '') ? date('d M Y', strtotime($pvExpiresAt)) : 'No Expiry';
?>
<div class="modal fade" id="planValidityModal" tabindex="-1" aria-labelledby="planValidityModalLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 430px;">
        <div class="modal-content border-0 shadow-lg overflow-hidden" style="border-radius: 16px;">
            <div class="modal-header border-0 text-white px-4 py-3" style="background: <?= $pvHeaderBg ?>;">
                <div class="d-flex align-items-center gap-2">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 34px; height: 34px; background: rgba(255,255,255,0.2);">
                        <i class="bi <?= $pvIcon ?> fs-6"></i>
                    </span>
                    <div>
                        <h5 class="modal-title text-white mb-0 fw-bold" id="planValidityModalLabel" style="font-size: 1rem;">Plan Validity Notice</h5>
                        <div class="text-white-50" style="font-size: 0.72rem;">Active Subscription Status</div>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body px-4 py-3 bg-white">
                <div class="rounded-3 p-3 mb-3" style="background: <?= $pvAccentSoft ?>; border: 1px solid <?= $pvAccentBorder ?>;">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="text-uppercase fw-bold" style="font-size: 0.68rem; letter-spacing: 0.06em; color: <?= $pvAccentText ?>;">Current Plan</span>
                        <span class="badge rounded-pill px-2 py-1 text-white" style="background: <?= $pvHeaderBg ?>; font-size: 0.72rem;"><?= $pvPlanName ?></span>
                    </div>
                    <div class="fw-bold mb-1" style="font-size: 1.25rem; color: #0F172A;"><?= htmlspecialchars($pvHeadline, ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="d-flex align-items-center justify-content-between text-muted" style="font-size: 0.78rem;">
                        <span><i class="bi bi-calendar-event me-1"></i>Expires on</span>
                        <span class="fw-semibold text-dark"><?= htmlspecialchars($pvExpiryLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                </div>
                <p class="text-muted mb-0" style="font-size: 0.8rem;">
                    <i class="bi bi-info-circle me-1 text-primary"></i><?= htmlspecialchars($pvSubtext, ENT_QUOTES, 'UTF-8') ?> Click <strong>OK</strong> or <strong>Close</strong> to proceed with your tasks.
                </p>
            </div>
            <div class="modal-footer border-top bg-light px-4 py-2 d-flex justify-content-between align-items-center">
                <?php if (function_exists('isSuperAdmin') && isSuperAdmin()): ?>
                    <a href="<?= url('modules/settings/super_admin_panel.php') ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-sliders me-1"></i>Manage Plan
                    </a>
                <?php else: ?>
                    <span></span>
                <?php endif; ?>
                <button type="button" class="btn <?= $pvBtnClass ?> btn-sm px-4 fw-semibold" data-bs-dismiss="modal">
                    <i class="bi bi-check2-circle me-1"></i>OK
                </button>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var pvModalEl = document.getElementById('planValidityModal');
    if (pvModalEl && window.bootstrap && bootstrap.Modal) {
        new bootstrap.Modal(pvModalEl, { backdrop: 'static', keyboard: false }).show();
    }
});
</script>
<?php } ?>
<script>window.APP_BASE = <?= json_encode(APP_BASE) ?>;</script>
<script>window.APP_CSRF = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;</script>
<script src="<?= url('assets/js/theme.js') ?>?v=<?= file_exists(__DIR__ . '/../assets/js/theme.js') ? filemtime(__DIR__ . '/../assets/js/theme.js') : '5.1' ?>"></script>
<script src="<?= url('assets/js/sidebar.js') ?>?v=<?= file_exists(__DIR__ . '/../assets/js/sidebar.js') ? filemtime(__DIR__ . '/../assets/js/sidebar.js') : '5.1' ?>"></script>
<script>
function openOmniSearch() {
    var modalEl = document.getElementById('omniSearchModal');
    if (!modalEl) return;
    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    modal.show();
    setTimeout(function() {
        var input = document.getElementById('omniSearchInput');
        if (input) { input.focus(); input.select(); }
    }, 150);
}

document.addEventListener('keydown', function(e) {
    if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) {
        e.preventDefault();
        openOmniSearch();
    }
});

(function () {
    var modalEl = document.getElementById('omniSearchModal');
    var inputEl = document.getElementById('omniSearchInput');
    var resultsEl = document.getElementById('omniSearchResults');
    if (!modalEl || !inputEl || !resultsEl) return;

    var defaultHtml = resultsEl.innerHTML;
    var activeIndex = -1;
    var navItems = null;

    function collectNavItems() {
        if (navItems) return navItems;
        var seen = {};
        var items = [];
        document.querySelectorAll('.app-sidebar-link[href]').forEach(function (a) {
            var href = a.getAttribute('href') || '';
            if (!href || href === '#' || seen[href]) return;
            seen[href] = true;
            var labelEl = a.querySelector('.link-text');
            var label = (labelEl ? labelEl.textContent : a.textContent || '').trim();
            if (!label) return;
            var sectionEl = a.closest('.app-sidebar-section');
            var sectionLabelEl = sectionEl ? sectionEl.querySelector('.app-sidebar-section-label') : null;
            var section = sectionLabelEl ? sectionLabelEl.textContent.trim() : 'Navigation';
            var iconEl = a.querySelector('i');
            var iconClass = iconEl ? iconEl.className : 'bi bi-arrow-right-circle';
            items.push({ href: href, label: label, section: section, iconClass: iconClass });
        });
        resultsEl.querySelectorAll('a.list-group-item[href]').forEach(function (a) {
            var href = a.getAttribute('href') || '';
            if (!href || seen[href]) return;
            seen[href] = true;
            var titleEl = a.querySelector('.fw-semibold');
            var subEl = a.querySelector('.small');
            var label = titleEl ? titleEl.textContent.trim() : a.textContent.trim();
            var section = subEl ? subEl.textContent.trim() : 'Quick Navigation';
            items.push({ href: href, label: label, section: section, iconClass: 'bi bi-compass' });
        });
        navItems = items;
        return items;
    }

    function getVisibleLinks() {
        return Array.prototype.slice.call(resultsEl.querySelectorAll('a.list-group-item[href]'));
    }

    function setActive(idx) {
        var links = getVisibleLinks();
        links.forEach(function (el) {
            el.classList.remove('is-active');
            el.removeAttribute('aria-selected');
        });
        if (!links.length) { activeIndex = -1; return; }
        activeIndex = (idx + links.length) % links.length;
        var target = links[activeIndex];
        target.classList.add('is-active');
        target.setAttribute('aria-selected', 'true');
        target.scrollIntoView({ block: 'nearest' });
    }

    function renderQuery(q) {
        var term = (q || '').trim().toLowerCase();
        if (!term) {
            resultsEl.innerHTML = defaultHtml;
            activeIndex = -1;
            return;
        }
        var matches = collectNavItems().filter(function (item) {
            return item.label.toLowerCase().indexOf(term) !== -1 || item.section.toLowerCase().indexOf(term) !== -1;
        });
        if (!matches.length) {
            resultsEl.innerHTML = '<div class="p-4 text-center text-muted small"><i class="bi bi-search d-block fs-4 mb-2 opacity-50" aria-hidden="true"></i>No matching pages found for &ldquo;' + term.replace(/[<>&"]/g, '') + '&rdquo;.</div>';
            activeIndex = -1;
            return;
        }
        var wrap = document.createElement('div');
        wrap.className = 'p-3';
        var hdr = document.createElement('div');
        hdr.className = 'text-uppercase text-muted fw-bold';
        hdr.style.cssText = 'font-size:0.6875rem;letter-spacing:0.06em;margin-bottom:0.5rem;';
        hdr.textContent = 'Matching Pages (' + matches.length + ')';
        wrap.appendChild(hdr);
        var list = document.createElement('div');
        list.className = 'list-group list-group-flush gap-1';
        matches.forEach(function (m) {
            var a = document.createElement('a');
            a.href = m.href;
            a.className = 'list-group-item list-group-item-action border-0 rounded px-2 py-2 d-flex align-items-center gap-3';
            var badge = document.createElement('span');
            badge.className = 'metric-card-icon sm bg-light text-primary';
            var icon = document.createElement('i');
            icon.className = m.iconClass;
            icon.setAttribute('aria-hidden', 'true');
            badge.appendChild(icon);
            var txt = document.createElement('div');
            var title = document.createElement('div');
            title.className = 'fw-semibold text-dark';
            title.textContent = m.label;
            var sub = document.createElement('div');
            sub.className = 'text-muted small';
            sub.textContent = m.section;
            txt.appendChild(title);
            txt.appendChild(sub);
            a.appendChild(badge);
            a.appendChild(txt);
            list.appendChild(a);
        });
        wrap.appendChild(list);
        resultsEl.innerHTML = '';
        resultsEl.appendChild(wrap);
        setActive(0);
    }

    inputEl.addEventListener('input', function () {
        renderQuery(inputEl.value);
    });

    inputEl.addEventListener('keydown', function (e) {
        var links = getVisibleLinks();
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (links.length) setActive(activeIndex + 1);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (links.length) setActive(activeIndex <= 0 ? links.length - 1 : activeIndex - 1);
        } else if (e.key === 'Enter') {
            if (links.length && activeIndex >= 0 && links[activeIndex]) {
                e.preventDefault();
                links[activeIndex].click();
            }
        }
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        inputEl.value = '';
        resultsEl.innerHTML = defaultHtml;
        activeIndex = -1;
    });
})();

(function () {
    var toastStack = 0;
    window.crmShowToast = function (msg, ok) {
        var text = String(msg || '');
        if (!text) return;
        var host = document.getElementById('crmToastStack');
        if (!host) {
            host = document.createElement('div');
            host.id = 'crmToastStack';
            host.setAttribute('aria-live', 'polite');
            host.setAttribute('aria-atomic', 'false');
            host.className = 'position-fixed end-0 p-3 d-flex flex-column gap-2';
            host.style.cssText = 'bottom:0;z-index:1090;max-width:min(92vw,380px);pointer-events:none;';
            document.body.appendChild(host);
        }
        var el = document.createElement('div');
        el.className = 'toast align-items-center border-0 shadow ' + (ok ? 'text-bg-success' : 'text-bg-danger');
        el.setAttribute('role', 'alert');
        el.style.pointerEvents = 'auto';
        el.innerHTML = '<div class="d-flex"><div class="toast-body small fw-semibold"></div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button></div>';
        el.querySelector('.toast-body').textContent = text;
        host.appendChild(el);
        toastStack += 1;
        var updateOffsets = function () {
            var items = host.querySelectorAll('.toast');
            var offset = 12;
            items.forEach(function (node) {
                node.style.marginBottom = '0';
            });
            for (var i = items.length - 1; i >= 0; i--) {
                items[i].style.marginBottom = offset + 'px';
                offset += items[i].offsetHeight + 8;
            }
        };
        var toast = bootstrap.Toast.getOrCreateInstance(el, { delay: 3200 });
        el.addEventListener('shown.bs.toast', updateOffsets);
        el.addEventListener('hidden.bs.toast', function () {
            el.remove();
            toastStack = Math.max(0, toastStack - 1);
            updateOffsets();
        });
        toast.show();
    };
})();
</script>
</body>
</html>
