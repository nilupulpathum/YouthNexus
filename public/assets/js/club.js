/**
 * club.js — client behaviour for club roster pages (presentation-only demo).
 * Modal open/close + filter-panel toggle come from divisional-workflows.js
 * via [data-modal-open], [data-modal-close] and [data-filter-toggle].
 */
document.addEventListener('DOMContentLoaded', () => {
    const input = document.getElementById('club-member-search');
    const body = document.getElementById('club-roster-body');
    const roleSel = document.getElementById('club-member-role');
    const statusSel = document.getElementById('club-member-status');
    const emptyState = document.querySelector('#panel-roster [data-empty-state]');
    const countEl = document.querySelector('[data-roster-count]');
    const tabBadge = document.querySelector('[data-tab-count="roster"]');

    const applyRosterFilters = () => {
        if (!body) return;
        const q = (input ? input.value.trim().toLowerCase() : '');
        const r = roleSel ? roleSel.value.toLowerCase() : '';
        const s = statusSel ? statusSel.value : '';
        let visible = 0;
        body.querySelectorAll('tr').forEach((row) => {
            const okQ = !q || (row.getAttribute('data-search') || '').includes(q);
            const okR = !r || (row.getAttribute('data-role') || '').toLowerCase() === r;
            const okS = !s || (row.getAttribute('data-status') || '') === s;
            const show = okQ && okR && okS;
            row.dataset.filterMatch = show ? 'true' : 'false';
            row.hidden = !show;
            if (show) visible += 1;
        });
        // Filtered-out rows leave the bulk selection so select-all and the
        // submitted IDs only ever cover visible pending rows.
        const cleared = [];
        body.querySelectorAll('[data-bulk-check]').forEach((c) => {
            if (c.checked && c.closest('tr')?.hidden) { c.checked = false; cleared.push(c); }
        });
        if (cleared.length) cleared[cleared.length - 1].dispatchEvent(new Event('change'));
        if (emptyState) emptyState.classList.toggle('is-visible', visible === 0);
        if (countEl) countEl.textContent = visible + (visible === 1 ? ' member' : ' members');
        if (tabBadge) tabBadge.textContent = String(visible);
        if (window.ynPager && typeof window.ynPager.update === 'function') {
            window.ynPager.update();
        }
    };

    if (body) {
        if (input) input.addEventListener('input', applyRosterFilters);
        if (roleSel) roleSel.addEventListener('change', applyRosterFilters);
        if (statusSel) statusSel.addEventListener('change', applyRosterFilters);
        document.querySelector('[data-roster-apply]')?.addEventListener('click', applyRosterFilters);
        document.querySelector('[data-roster-reset]')?.addEventListener('click', () => {
            if (roleSel) roleSel.value = '';
            if (statusSel) statusSel.value = '';
            if (input) input.value = '';
            applyRosterFilters();
        });
        applyRosterFilters();
    }

    const toast = document.getElementById('roster-toast');
    let toastTimer = null;
    const showToast = (msg) => {
        if (!toast) return;
        toast.textContent = msg;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toast.hidden = true; }, 3500);
    };

    const closeModal = (modal) => {
        const btn = modal?.querySelector('.dw-modal__dialog [data-modal-close]');
        if (btn) btn.click();
        else if (modal) modal.hidden = true;
    };

    const pillFor = (statusKey, text) => {
        const pill = document.createElement('span');
        pill.className = `dw-status dw-status--${statusKey}`;
        pill.textContent = text;
        return pill;
    };

    // Assign-role modal (president) — fills the real POST form.
    const modal = document.getElementById('assign-modal');
    if (modal && body) {
        const memberEl = document.getElementById('assign-member');
        const currentEl = document.getElementById('assign-current');
        const assignRoleSel = document.getElementById('assign-role');
        const warning = document.getElementById('assign-warning');
        const memberIdInput = document.getElementById('assign-member-id');

        const roleLabel = (value) => value.replace(/^Club/, '') === 'Member' ? 'Member' : value.replace(/^Club/, '');
        const occupantOf = (label, excludeId) => {
            const rows = Array.from(body.querySelectorAll('tr'));
            const hit = rows.find((r) => (r.getAttribute('data-role') || '').toLowerCase() === label.toLowerCase()
                && String(r.getAttribute('data-id') || '') !== String(excludeId || ''));
            return hit ? hit.getAttribute('data-name') : '';
        };

        const refreshWarning = () => {
            if (assignRoleSel.value === 'ClubMember') {
                warning.hidden = true;
                return;
            }
            const label = roleLabel(assignRoleSel.value);
            const holder = occupantOf(label, memberIdInput ? memberIdInput.value : '');
            if (holder) {
                warning.textContent = `${label} is held by ${holder} — confirming revokes them to General Member first.`;
                warning.hidden = false;
            } else {
                warning.hidden = true;
            }
        };

        const bindAssign = (btn) => btn.addEventListener('click', () => {
            const targetRow = btn.closest('tr');
            memberEl.textContent = targetRow.getAttribute('data-name') || '';
            currentEl.textContent = targetRow.getAttribute('data-role') || '';
            if (memberIdInput) memberIdInput.value = targetRow.getAttribute('data-id') || '';
            refreshWarning();
        });
        body.querySelectorAll('[data-action="assign"]').forEach(bindAssign);

        assignRoleSel.addEventListener('change', refreshWarning);

        // Member review modal (president) — fills the real POST form.
        const mrModal = document.getElementById('member-review-modal');
        if (mrModal) {
            const mrTitle = document.getElementById('mr-title');
            const mrDetails = document.getElementById('mr-details');
            const mrRemarks = document.getElementById('mr-remarks');
            const mrErr = document.getElementById('mr-error');
            const mrImpact = document.getElementById('mr-impact');
            const mrMemberId = document.getElementById('mr-member-id');
            const mrForm = document.getElementById('member-review-form');
            const MR_NEUTRAL = 'Approving adds them as a General Member of the club. Rejecting discards the application with your note.';
            let activeReviewAction = 'approve';
            const MR_FIELDS = [
                ['Email', 'email'], ['Phone', 'phone'], ['Address', 'address'],
                ['NIC', 'nic'], ['Role', 'role'], ['Joined', 'joined'],
            ];

            mrModal.querySelectorAll('[data-review-action]').forEach((btn) => {
                const preview = () => {
                    activeReviewAction = btn.getAttribute('data-review-action') || 'approve';
                    if (mrImpact) {
                        mrImpact.textContent = activeReviewAction === 'reject'
                            ? 'Rejecting moves this registration to Rejected Registrations with your decision note.'
                            : 'Approving activates this applicant as a General Member of the club.';
                    }
                };
                btn.addEventListener('mouseenter', preview);
                btn.addEventListener('focus', preview);
                btn.addEventListener('click', preview);
            });

            body.querySelectorAll('[data-action="member-review"]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const reviewRow = btn.closest('tr');
                    if (mrMemberId) mrMemberId.value = reviewRow.getAttribute('data-id') || '';
                    mrTitle.textContent = reviewRow.getAttribute('data-name') || 'Review member';
                    mrDetails.textContent = '';
                    MR_FIELDS.forEach(([label, key]) => {
                        const row = document.createElement('div');
                        row.className = 'dw-metric';
                        const lab = document.createElement('span');
                        lab.textContent = label;
                        const val = document.createElement('strong');
                        val.textContent = reviewRow.getAttribute(`data-${key}`) || '—';
                        row.appendChild(lab);
                        row.appendChild(val);
                        mrDetails.appendChild(row);
                    });
                    activeReviewAction = 'approve';
                    if (mrImpact) mrImpact.textContent = MR_NEUTRAL;
                    mrRemarks.value = '';
                    mrErr.hidden = true;
                });
            });

            if (mrForm) {
                mrForm.addEventListener('submit', (e) => {
                    const decision = e.submitter?.value || activeReviewAction;
                    if (decision === 'reject' && !mrRemarks.value.trim()) {
                        e.preventDefault();
                        mrErr.textContent = 'Please add a note explaining the rejection.';
                        mrErr.hidden = false;
                        mrRemarks.focus();
                    }
                });
            }
        }

        // Roster bulk review (president) — checkboxes post member_ids[]
        // through the bulk form; the server re-validates everything.
        const bulkBar = document.getElementById('member-bulkbar');
        const bulkForm = document.getElementById('member-bulk-form');
        if (bulkBar && bulkForm && body) {
            const bulkChecks = Array.from(body.querySelectorAll('[data-bulk-check]'));
            const bulkCount = bulkBar.querySelector('[data-bulk-count]');
            const bulkRemarks = document.getElementById('bulk-remarks');
            const bulkErr = document.getElementById('bulk-error');
            const bulkSelectAll = document.getElementById('bulk-select-all');
            // The selection is the visible pending rows on this page: hidden
            // rows (filtered out or on another page) never count or submit.
            const visibleChecks = () => bulkChecks.filter((c) => !(c.closest('tr')?.hidden ?? false));
            const clearHiddenSelections = () => {
                bulkChecks.forEach((c) => { if (c.closest('tr')?.hidden) c.checked = false; });
            };
            const refreshBulk = () => {
                const visible = visibleChecks();
                const n = visible.filter((c) => c.checked).length;
                if (bulkCount) bulkCount.textContent = `${n} selected`;
                bulkBar.hidden = n === 0;
                if (bulkErr) bulkErr.hidden = true;
                if (bulkSelectAll) {
                    bulkSelectAll.checked = visible.length > 0 && visible.every((c) => c.checked);
                }
            };
            bulkChecks.forEach((c) => c.addEventListener('change', refreshBulk));
            if (bulkSelectAll) {
                bulkSelectAll.addEventListener('change', () => {
                    visibleChecks().forEach((c) => { c.checked = bulkSelectAll.checked; });
                    refreshBulk();
                });
            }
            // Page changes hide rows without notifying: drop selections that
            // left the visible page. Filter changes are handled in
            // applyRosterFilters above.
            const rosterPager = document.querySelector('[data-yn-page-target="club-roster-body"]');
            if (rosterPager) {
                rosterPager.addEventListener('click', () => {
                    clearHiddenSelections();
                    refreshBulk();
                });
            }
            bulkForm.addEventListener('submit', (e) => {
                clearHiddenSelections();
                const action = e.submitter?.value || '';
                if (!bulkChecks.some((c) => c.checked)) {
                    e.preventDefault();
                    return;
                }
                if (action === 'reject' && bulkRemarks && !bulkRemarks.value.trim()) {
                    e.preventDefault();
                    if (bulkErr) {
                        bulkErr.textContent = 'Please add a note explaining the rejection.';
                        bulkErr.hidden = false;
                    }
                    bulkRemarks.focus();
                }
            });
            refreshBulk();
        }
    }

    // Shared member-field rules. The server is authoritative; this only
    // avoids a round trip for mistakes the secretary can see immediately.
    const memberFieldError = (v) => {
        if (!v.name || !v.nic || !v.email || !v.phone || !v.address) return 'All fields are required.';
        const firstSpace = v.name.search(/\s/);
        const firstName = firstSpace < 0 ? v.name : v.name.slice(0, firstSpace);
        const lastName = firstSpace < 0 ? '' : v.name.slice(firstSpace).trim();
        if (!lastName || firstName.length > 50 || lastName.length > 50) {
            return 'Enter a first and last name of up to 50 characters each.';
        }
        if (v.email.length > 100 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.email)) {
            return 'Enter a valid email address of up to 100 characters.';
        }
        if (!/^[0-9+(). -]{7,20}$/.test(v.phone)) return 'Enter a valid phone number of 7 to 20 characters.';
        if (v.address.length > 255) return 'Address must be 255 characters or fewer.';
        if (!/^[A-Za-z0-9-]{5,20}$/.test(v.nic)) return 'Enter a valid NIC of 5 to 20 letters, numbers, or hyphens.';
        return '';
    };

    // Register-member modal (secretary) — client checks, then real POST.
    const regModal = document.getElementById('club-register-modal');
    const form = document.getElementById('club-register-form');
    if (regModal && form && body) {
        const err = document.getElementById('reg-error');
        form.addEventListener('submit', (e) => {
            const values = {
                name: document.getElementById('reg-name').value.trim(),
                nic: document.getElementById('reg-nic').value.trim(),
                email: document.getElementById('reg-email').value.trim(),
                phone: document.getElementById('reg-phone').value.trim(),
                address: document.getElementById('reg-address').value.trim(),
            };
            const fail = (m) => { e.preventDefault(); err.textContent = m; err.hidden = false; };
            err.hidden = true;
            const problem = memberFieldError(values);
            if (problem) return fail(problem);
            const dupEmail = Array.from(body.querySelectorAll('tr'))
                .some((r) => (r.getAttribute('data-email') || '').toLowerCase() === values.email.toLowerCase());
            if (dupEmail) return fail('This email is already registered — back to the form.');
        });
    }

    // Rejected registrations (secretary) — edit + resubmit, and delete.
    const rejectedBody = document.getElementById('club-rejected-body');
    const reModal = document.getElementById('rejected-edit-modal');
    const reForm = document.getElementById('rejected-edit-form');
    if (rejectedBody && reModal && reForm) {
        const reErr = document.getElementById('re-error');
        const reReason = document.getElementById('re-reason');
        const reMemberId = document.getElementById('re-member-id');
        const reFields = {
            name: document.getElementById('re-name'),
            nic: document.getElementById('re-nic'),
            email: document.getElementById('re-email'),
            phone: document.getElementById('re-phone'),
            address: document.getElementById('re-address'),
        };

        rejectedBody.querySelectorAll('[data-action="edit-rejected"]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const row = btn.closest('tr');
                reMemberId.value = row.getAttribute('data-id') || '';
                Object.entries(reFields).forEach(([key, input]) => {
                    input.value = row.getAttribute(`data-${key}`) || '';
                });
                reReason.textContent = '';
                const line = document.createElement('div');
                line.className = 'dw-metric';
                const label = document.createElement('span');
                label.textContent = 'Rejected because';
                const value = document.createElement('strong');
                value.textContent = row.getAttribute('data-reason') || '—';
                line.appendChild(label);
                line.appendChild(value);
                reReason.appendChild(line);
                reErr.hidden = true;
            });
        });

        reForm.addEventListener('submit', (e) => {
            const values = {};
            Object.entries(reFields).forEach(([key, input]) => { values[key] = input.value.trim(); });
            reErr.hidden = true;
            const problem = memberFieldError(values);
            if (problem) {
                e.preventDefault();
                reErr.textContent = problem;
                reErr.hidden = false;
            }
        });
    }

    document.querySelectorAll('[data-confirm]').forEach((el) => {
        el.addEventListener('click', (e) => {
            if (!window.confirm(el.getAttribute('data-confirm'))) e.preventDefault();
        });
    });
});

/* ---- club/events ---- */
if (document.getElementById('club-event-search')) {

document.addEventListener('DOMContentLoaded', () => {
    const list = document.getElementById('club-event-list');
    const search = document.getElementById('club-event-search');
    const statusSel = document.getElementById('club-event-status');
    const dateFrom = document.getElementById('club-event-date-from');
    const dateTo = document.getElementById('club-event-date-to');
    const typeSel = document.getElementById('club-event-type');
    const empty = document.getElementById('club-event-empty');
    const countEl = document.querySelector('[data-event-count]');

    const applyFilters = () => {
        if (!list) return;
        const q = (search ? search.value.trim().toLowerCase() : '');
        const s = statusSel ? statusSel.value : '';
        const from = dateFrom ? dateFrom.value : '';
        const to = dateTo ? dateTo.value : '';
        const t = typeSel ? typeSel.value.toLowerCase() : '';
        let visible = 0;
        list.querySelectorAll('[data-event-card]').forEach(card => {
            const cardDate = card.getAttribute('data-date') || '';
            const okQ = !q || (card.getAttribute('data-search') || '').includes(q);
            const okS = !s || (card.getAttribute('data-status') || '') === s;
            const okFrom = !from || (cardDate !== '' && cardDate >= from);
            const okTo = !to || (cardDate !== '' && cardDate <= to);
            const okT = !t || (card.getAttribute('data-type') || '') === t;
            const show = okQ && okS && okFrom && okTo && okT;
            card.style.display = show ? '' : 'none';
            if (show) visible += 1;
        });
        if (empty) empty.hidden = visible !== 0;
        if (countEl) countEl.textContent = visible + (visible === 1 ? ' event' : ' events');
    };
    [search, statusSel, dateFrom, dateTo, typeSel].forEach(el => {
        if (el) el.addEventListener('input', applyFilters);
        if (el) el.addEventListener('change', applyFilters);
    });
    document.querySelector('[data-event-apply]')?.addEventListener('click', applyFilters);
    document.querySelector('[data-event-reset]')?.addEventListener('click', () => {
        if (search) search.value = '';
        if (statusSel) statusSel.value = '';
        if (dateFrom) dateFrom.value = '';
        if (dateTo) dateTo.value = '';
        if (typeSel) typeSel.value = '';
        applyFilters();
    });
    applyFilters();


    const toast = document.getElementById('club-toast');
    let toastTimer = null;
    const showToast = (msg) => {
        if (!toast) return;
        toast.textContent = msg;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toast.hidden = true; }, 3500);
    };

    // President decision modal (mirrors eventapproval: remarks mandatory on request-changes).
    const modal = document.getElementById('event-decision-modal');
    if (modal && list) {
        const titleEl = document.getElementById('ed-title');
        const metaEl = document.getElementById('ed-meta');
        const submitterEl = document.getElementById('ed-submitter');
        const remarks = document.getElementById('ed-remarks');
        const err = document.getElementById('ed-error');
        const impact = document.getElementById('ed-impact');
        const eventIdInput = document.getElementById('ed-event-id');
        const decisionForm = document.getElementById('event-decision-form');
        const decisionButtons = modal.querySelectorAll('[data-decision]');
        let target = null;
        let activeDecision = '';

        const copy = {
            approve: {
                title: 'Impact of approval',
                body: 'Approving publishes this event to the club calendar and notifies the secretary. It becomes visible for attendance tracking once it occurs.'
            },
            'request-changes': {
                title: 'Impact of requesting changes',
                body: 'Requesting changes notifies the secretary with your official remarks. The event stays unapproved and off the club calendar.'
            },
            '': {
                title: 'Choose a review action',
                body: 'Approve event publishes it to the club calendar. Request changes requires official remarks and keeps the event off the club calendar until the secretary resubmits it.'
            }
        };
        const refreshImpact = (decision) => {
            const text = copy[decision] || copy[''];
            impact.classList.toggle('is-reject', decision === 'request-changes');
            impact.querySelector('strong').textContent = text.title;
            impact.querySelector('p').textContent = text.body;
        };
        refreshImpact('');

        decisionButtons.forEach(btn => {
            const decision = btn.getAttribute('data-decision') || btn.value || '';
            const preview = () => { activeDecision = decision; err.hidden = true; refreshImpact(decision); };
            btn.addEventListener('mouseenter', preview);
            btn.addEventListener('focus', preview);
            btn.addEventListener('click', preview);
        });

        const close = () => { modal.hidden = true; modal.setAttribute('aria-hidden', 'true'); document.body.style.overflow = ''; };
        modal.querySelectorAll('[data-modal-close]').forEach(b => b.addEventListener('click', close));
        modal.addEventListener('click', (e) => { if (e.target === modal || e.target.classList.contains('dw-modal__backdrop')) close(); });

        list.querySelectorAll('[data-action="review"]').forEach(btn => {
            btn.addEventListener('click', () => {
                target = btn.closest('[data-event-card]');
                if (eventIdInput) eventIdInput.value = target.getAttribute('data-id') || '';
                titleEl.textContent = target.getAttribute('data-title') || 'Review event';
                metaEl.textContent = target.getAttribute('data-meta') || '';
                const by = target.getAttribute('data-submitter') || '';
                submitterEl.textContent = by ? ('Submitted by ' + by) : '';
                activeDecision = '';
                remarks.value = '';
                err.hidden = true;
                refreshImpact('');
                modal.hidden = false;
                modal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
            });
        });

        if (decisionForm) {
            decisionForm.addEventListener('submit', (e) => {
                const decision = (e.submitter && e.submitter.value) || activeDecision;
                err.hidden = true;
                refreshImpact(decision);
                if (decision === 'request-changes' && !remarks.value.trim()) {
                    e.preventDefault();
                    err.textContent = 'Please provide remarks explaining the requested changes.';
                    err.hidden = false;
                    remarks.focus();
                }
            });
        }
    }

    // Secretary create-event modal (per owner mock: error banner + red
    // date state when the selected date/time has already passed).
    const openBtn = document.getElementById('club-event-open');
    const evModal = document.getElementById('club-event-modal');
    const form = document.getElementById('club-event-form');
    if (openBtn && evModal && form && list) {
        const banner = document.getElementById('ev-banner');
        const err = document.getElementById('ev-error');
        const dateInput = document.getElementById('ev-date');
        const timeInput = document.getElementById('ev-time');
        const dateErr = document.getElementById('ev-date-error');

        const clearDateError = () => {
            banner.hidden = true;
            dateErr.hidden = true;
            dateInput.classList.remove('is-invalid');
        };

        const open = () => {
            form.reset();
            err.hidden = true;
            clearDateError();
            evModal.hidden = false;
            evModal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
        };
        const close = () => { evModal.hidden = true; evModal.setAttribute('aria-hidden', 'true'); document.body.style.overflow = ''; };
        openBtn.addEventListener('click', open);
        evModal.querySelectorAll('[data-modal-close]').forEach(b => b.addEventListener('click', close));
        evModal.addEventListener('click', (e) => { if (e.target === evModal || e.target.classList.contains('dw-modal__backdrop')) close(); });
        dateInput.addEventListener('input', clearDateError);
        timeInput.addEventListener('input', clearDateError);

        form.addEventListener('submit', (e) => {
            const title = document.getElementById('ev-title').value.trim();
            const dateVal = dateInput.value;
            const timeVal = timeInput.value;
            const location = document.getElementById('ev-location').value.trim();
            const type = document.getElementById('ev-type').value;
            const fail = (m) => { e.preventDefault(); err.textContent = m; err.hidden = false; };
            err.hidden = true;
            if (!title || !dateVal || !timeVal || !location || !type) return fail('All fields are required.');
            const dt = new Date(dateVal + 'T' + timeVal);
            if (isNaN(dt.getTime())) return fail('Enter a valid date and time.');
            if (dt <= new Date()) {
                e.preventDefault();
                banner.hidden = false;
                dateErr.hidden = false;
                dateInput.classList.add('is-invalid');
                dateInput.focus();
                return;
            }
            const budget = Number(document.getElementById('ev-budget').value);
            if (!Number.isFinite(budget) || budget <= 0) {
                return fail('Enter a valid budget amount.');
            }
        });
    }
    // Secretary edit-event modal (pending stays pending; approved/rejected resubmit).
    const editModal = document.getElementById('club-event-edit-modal');
    const editForm = document.getElementById('club-event-edit-form');
    if (editModal && editForm && list) {
        const editError = document.getElementById('club-event-edit-error');
        const closeEdit = () => { editModal.hidden = true; editModal.setAttribute('aria-hidden', 'true'); document.body.style.overflow = ''; };
        list.querySelectorAll('[data-edit-event]').forEach(btn => {
            btn.addEventListener('click', () => {
                document.getElementById('club-event-edit-id').value = btn.dataset.editEvent;
                document.getElementById('club-event-edit-title-input').value = btn.dataset.title || '';
                document.getElementById('club-event-edit-type').value = btn.dataset.type || '';
                document.getElementById('club-event-edit-date').value = btn.dataset.date || '';
                document.getElementById('club-event-edit-time').value = btn.dataset.time || '';
                document.getElementById('club-event-edit-location').value = btn.dataset.location || '';
                document.getElementById('club-event-edit-budget').value = btn.dataset.budget || '';
                editError.hidden = true;
                editModal.hidden = false;
                editModal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
            });
        });
        editModal.querySelectorAll('[data-modal-close]').forEach(b => b.addEventListener('click', closeEdit));
        editModal.addEventListener('click', (e) => { if (e.target === editModal || e.target.classList.contains('dw-modal__backdrop')) closeEdit(); });
        editForm.addEventListener('submit', (e) => {
            const err = editError;
            const fail = (m) => { e.preventDefault(); err.textContent = m; err.hidden = false; };
            err.hidden = true;
            if (!editForm.checkValidity()) return fail('Complete all required fields.');
            const eventAt = new Date(
                document.getElementById('club-event-edit-date').value + 'T' + document.getElementById('club-event-edit-time').value
            );
            if (Number.isNaN(eventAt.getTime()) || eventAt <= new Date()) {
                return fail('Choose a date and time in the future.');
            }
            const budget = Number(document.getElementById('club-event-edit-budget').value);
            if (!isFinite(budget) || budget <= 0) {
                fail('Enter a valid budget amount.');
            }
        });
    }

    // Secretary delete-event modal (rejected only; attendance/RSVP block).
    const deleteModal = document.getElementById('club-event-delete-modal');
    if (deleteModal && list) {
        const closeDelete = () => { deleteModal.hidden = true; deleteModal.setAttribute('aria-hidden', 'true'); document.body.style.overflow = ''; };
        list.querySelectorAll('[data-delete-event]').forEach(btn => {
            btn.addEventListener('click', () => {
                document.getElementById('club-event-delete-id').value = btn.dataset.deleteEvent;
                document.getElementById('club-event-delete-name').textContent = 'Delete "' + (btn.dataset.title || '') + '"? Recorded attendance or RSVP responses block deletion.';
                deleteModal.hidden = false;
                deleteModal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
            });
        });
        deleteModal.querySelectorAll('[data-modal-close]').forEach(b => b.addEventListener('click', closeDelete));
        deleteModal.addEventListener('click', (e) => { if (e.target === deleteModal || e.target.classList.contains('dw-modal__backdrop')) closeDelete(); });
    }

    // Mark-complete + evidence modal (secretary) — fills the real POST form.
    const cpModal = document.getElementById('club-complete-modal');
    if (cpModal && list) {
        const metaEl = document.getElementById('cp-meta');
        const sheet = document.getElementById('cp-sheet');
        const err = document.getElementById('cp-error');
        const eventIdInput = document.getElementById('cp-event-id');
        const completeForm = document.getElementById('club-complete-form');

        list.querySelectorAll('[data-action="complete"]').forEach(btn => {
            btn.addEventListener('click', () => {
                const target = btn.closest('[data-event-card]');
                if (eventIdInput) eventIdInput.value = target.getAttribute('data-id') || '';
                metaEl.textContent = target.getAttribute('data-title') || '';
                sheet.value = '';
                err.hidden = true;
            });
        });

        if (completeForm) {
            completeForm.addEventListener('submit', (e) => {
                if (!sheet.files.length) {
                    e.preventDefault();
                    err.textContent = 'Attach the attendance sheet — evidence is required to complete an event.';
                    err.hidden = false;
                    sheet.focus();
                }
            });
        }
    }
});

}

/* ---- club/attendance ---- */
if (document.getElementById('att-event')) {

document.addEventListener('DOMContentLoaded', () => {
    // Secretary marking UI — rosters are server-rendered per event;
    // forms POST to club/saveAttendance natively after client checks.
    const eventSel = document.getElementById('att-event');
    const singleEvent = document.getElementById('att-single-event');
    const bulkEvent = document.getElementById('att-bulk-event');
    if (eventSel) {
        eventSel.addEventListener('change', () => {
            const id = eventSel.value;
            if (singleEvent) singleEvent.value = id;
            if (bulkEvent) bulkEvent.value = id;
            document.querySelectorAll('[data-attendance-panel]').forEach((panel) => {
                panel.hidden = panel.getAttribute('data-attendance-panel') !== id;
            });
        });
    }

    // Tabs.
    const tabSingle = document.getElementById('tab-single');
    const tabBulk = document.getElementById('tab-bulk');
    const paneSingle = document.getElementById('pane-single');
    const paneBulk = document.getElementById('pane-bulk');
    if (tabSingle && tabBulk) {
        const selectTab = (single) => {
            tabSingle.classList.toggle('is-active', single);
            tabBulk.classList.toggle('is-active', !single);
            tabSingle.setAttribute('aria-selected', single ? 'true' : 'false');
            tabBulk.setAttribute('aria-selected', single ? 'false' : 'true');
            paneSingle.hidden = !single;
            paneBulk.hidden = single;
        };
        tabSingle.addEventListener('click', () => selectTab(true));
        tabBulk.addEventListener('click', () => selectTab(false));
    }

    // Time-range check shared by both forms (empty times allowed).
    const checkRange = (inEl, outEl, errEl) => {
        errEl.hidden = true;
        if (inEl.value && outEl.value && outEl.value <= inEl.value) {
            errEl.textContent = 'End time must be after start time.';
            errEl.hidden = false;
            return false;
        }
        return true;
    };

    // Single entry.
    const singleForm = document.getElementById('att-single-form');
    if (singleForm) {
        singleForm.addEventListener('submit', (e) => {
            const err = document.getElementById('att-session-error');
            if (!checkRange(document.getElementById('att-in'), document.getElementById('att-out'), err)) {
                e.preventDefault();
            }
        });
    }

    // Bulk CSV.
    const bulkForm = document.getElementById('att-bulk-form');
    if (bulkForm) {
        const csv = document.getElementById('att-csv');
        const csvName = document.getElementById('att-csv-name');
        const bulkErr = document.getElementById('att-bulk-error');
        csv.addEventListener('change', () => {
            if (csv.files.length) {
                csvName.textContent = 'Selected: ' + csv.files[0].name;
                csvName.hidden = false;
            } else {
                csvName.hidden = true;
            }
        });
        bulkForm.addEventListener('submit', (e) => {
            bulkErr.hidden = true;
            if (!csv.files.length) {
                e.preventDefault();
                bulkErr.textContent = 'Choose a CSV file first.';
                bulkErr.hidden = false;
                return;
            }
            if (!checkRange(document.getElementById('att-bulk-in'), document.getElementById('att-bulk-out'), bulkErr)) {
                e.preventDefault();
            }
        });
    }
});

}

/* ---- club/attendanceSessions ---- */
if (document.getElementById('club-sessions-body')) {

document.addEventListener('DOMContentLoaded', () => {
    const body = document.getElementById('club-sessions-body');
    const search = document.getElementById('club-sessions-search');
    const statusSel = document.getElementById('club-sessions-status');
    const countEl = document.querySelector('[data-sessions-count]');
    const emptyState = document.querySelector('[data-empty-state]');

    const applyFilters = () => {
        if (!body) return;
        const q = search ? search.value.trim().toLowerCase() : '';
        const s = statusSel ? statusSel.value.toLowerCase() : '';
        let visible = 0;
        body.querySelectorAll('tr').forEach((row) => {
            const okQ = !q || (row.getAttribute('data-search') || '').includes(q);
            const okS = !s || (row.getAttribute('data-status') || '') === s;
            const show = okQ && okS;
            row.dataset.filterMatch = show ? 'true' : 'false';
            row.hidden = !show;
            if (show) visible += 1;
        });
        if (emptyState) emptyState.classList.toggle('is-visible', visible === 0);
        if (countEl) countEl.textContent = visible + (visible === 1 ? ' session' : ' sessions');
        if (window.ynPager && typeof window.ynPager.update === 'function') {
            window.ynPager.update();
        }
    };

    if (search) search.addEventListener('input', applyFilters);
    if (statusSel) statusSel.addEventListener('change', applyFilters);
    document.querySelector('[data-sessions-apply]')?.addEventListener('click', applyFilters);
    document.querySelector('[data-sessions-reset]')?.addEventListener('click', () => {
        if (search) search.value = '';
        if (statusSel) statusSel.value = '';
        applyFilters();
    });
    applyFilters();
});

}

/* ---- club/attendanceSession ---- */
if (document.getElementById('club-session-body')) {

document.addEventListener('DOMContentLoaded', () => {
    const body = document.getElementById('club-session-body');
    const search = document.getElementById('club-session-search');
    const statusSel = document.getElementById('club-session-status');
    const countEl = document.querySelector('[data-session-roster-count]');
    const emptyState = document.querySelector('[data-empty-state]');

    const applyFilters = () => {
        if (!body) return;
        const q = search ? search.value.trim().toLowerCase() : '';
        const s = statusSel ? statusSel.value.toLowerCase() : '';
        let visible = 0;
        body.querySelectorAll('tr').forEach((row) => {
            const okQ = !q || (row.getAttribute('data-search') || '').includes(q);
            const okS = !s || (row.getAttribute('data-status') || '') === s;
            const show = okQ && okS;
            row.dataset.filterMatch = show ? 'true' : 'false';
            row.hidden = !show;
            if (show) visible += 1;
        });
        if (emptyState) emptyState.classList.toggle('is-visible', visible === 0);
        if (countEl) countEl.textContent = visible + (visible === 1 ? ' member' : ' members');
        if (window.ynPager && typeof window.ynPager.update === 'function') {
            window.ynPager.update();
        }
    };

    if (search) search.addEventListener('input', applyFilters);
    if (statusSel) statusSel.addEventListener('change', applyFilters);
    document.querySelector('[data-session-apply]')?.addEventListener('click', applyFilters);
    document.querySelector('[data-session-reset]')?.addEventListener('click', () => {
        if (search) search.value = '';
        if (statusSel) statusSel.value = '';
        applyFilters();
    });
    applyFilters();
});

}

/* ---- club/assets ---- */
if (document.getElementById('club-asset-search')) {

document.addEventListener('DOMContentLoaded', () => {
    const body = document.getElementById('club-asset-body');
    const reqBody = document.getElementById('club-request-body');
    const trfBody = document.getElementById('club-transfer-body');
    const search = document.getElementById('club-asset-search');
    const categorySel = document.getElementById('club-asset-category');
    const statusSel = document.getElementById('club-asset-status');
    const empty = document.querySelector('#panel-inventory [data-empty-state]');
    const reqEmpty = document.querySelector('#panel-requests [data-empty-state]');
    const trfEmpty = document.querySelector('#panel-transfers [data-empty-state]');
    const count = document.querySelector('[data-asset-count]');
    const reqCount = document.querySelector('[data-request-count]');
    const trfCount = document.querySelector('[data-transfer-count]');
    const tabBadge = document.querySelector('[data-tab-count="inventory"]');
    const reqBadge = document.querySelector('[data-tab-count="requests"]');
    const trfBadge = document.querySelector('[data-tab-count="transfers"]');

    const applyFilters = () => {
        if (!body) return;
        const q = (search ? search.value.trim().toLowerCase() : '');
        const c = categorySel ? categorySel.value.toLowerCase() : '';
        const s = statusSel ? statusSel.value : '';
        let visible = 0;
        body.querySelectorAll('tr[data-asset-row]').forEach(row => {
            const okQ = !q || (row.getAttribute('data-search') || '').includes(q);
            const okC = !c || (row.getAttribute('data-category') || '') === c;
            const okS = !s || (row.getAttribute('data-status') || '') === s;
            const show = okQ && okC && okS;
            row.dataset.filterMatch = show ? 'true' : 'false';
            row.hidden = !show;
            if (show) visible += 1;
        });
        if (empty) empty.classList.toggle('is-visible', visible === 0);
        if (count) count.textContent = visible + (visible === 1 ? ' item' : ' items');
        if (tabBadge) tabBadge.textContent = String(visible);

        if (reqBody) {
            let rv = 0;
            reqBody.querySelectorAll('tr[data-request-row]').forEach(row => {
                const show = !q || (row.getAttribute('data-search') || '').includes(q);
                row.dataset.filterMatch = show ? 'true' : 'false';
                row.hidden = !show;
                if (show) rv += 1;
            });
            if (reqEmpty) reqEmpty.classList.toggle('is-visible', rv === 0);
            if (reqCount) reqCount.textContent = rv + (rv === 1 ? ' request' : ' requests');
            if (reqBadge) reqBadge.textContent = String(rv);
        }

        if (trfBody) {
            let tv = 0;
            trfBody.querySelectorAll('tr[data-transfer-row]').forEach(row => {
                const show = !q || (row.getAttribute('data-search') || '').includes(q);
                row.dataset.filterMatch = show ? 'true' : 'false';
                row.hidden = !show;
                if (show) tv += 1;
            });
            if (trfEmpty) trfEmpty.classList.toggle('is-visible', tv === 0);
            if (trfCount) trfCount.textContent = tv + (tv === 1 ? ' transfer' : ' transfers');
            if (trfBadge) trfBadge.textContent = String(tv);
        }

        if (window.ynPager && typeof window.ynPager.update === 'function') {
            window.ynPager.update();
        }
    };
    [search, categorySel, statusSel].forEach(el => {
        if (el) el.addEventListener('input', applyFilters);
        if (el) el.addEventListener('change', applyFilters);
    });
    document.querySelector('[data-asset-apply]')?.addEventListener('click', applyFilters);
    document.querySelector('[data-asset-reset]')?.addEventListener('click', () => {
        if (search) search.value = '';
        if (categorySel) categorySel.value = '';
        if (statusSel) statusSel.value = '';
        applyFilters();
    });

    const toast = document.getElementById('club-toast');
    let toastTimer = null;
    const showToast = (msg) => {
        if (!toast) return;
        toast.textContent = msg;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toast.hidden = true; }, 3500);
    };

    // Register-asset modal (secretary) — validates, then real POST.
    const assetModal = document.getElementById('club-asset-modal');
    const form = document.getElementById('club-asset-form');
    if (assetModal && form && body) {
        const err = document.getElementById('asset-error');

        form.addEventListener('submit', (e) => {
            const item = document.getElementById('asset-item').value;
            const qtyVal = document.getElementById('asset-qty').value.trim();
            const fail = (m) => { e.preventDefault(); err.textContent = m; err.hidden = false; };
            err.hidden = true;
            if (!item || !qtyVal) return fail('Select an item and enter a quantity.');
            const qty = Number(qtyVal);
            if (!isFinite(qty) || qty < 1) return fail('Quantity must be at least 1.');
        });
    }

    // Transfer-custody modal (treasurer) — fills the real POST form.
    const transferModal = document.getElementById('club-transfer-modal');
    if (transferModal && body) {
        const assetEl = document.getElementById('transfer-asset');
        const dateInput = document.getElementById('transfer-date');
        const note = document.getElementById('transfer-note');
        const err = document.getElementById('transfer-error');
        const itemIdInput = document.getElementById('transfer-item-id');
        const transferForm = document.getElementById('club-transfer-form');

        body.querySelectorAll('[data-action="transfer"]').forEach(btn => {
            btn.addEventListener('click', () => {
                const target = btn.closest('tr');
                if (itemIdInput) itemIdInput.value = target.getAttribute('data-id') || '';
                assetEl.textContent = target.getAttribute('data-name') || '';
                note.value = '';
                dateInput.value = '';
                err.hidden = true;
            });
        });

        if (transferForm) {
            transferForm.addEventListener('submit', (e) => {
                if (!dateInput.value) {
                    e.preventDefault();
                    err.textContent = 'Choose the transfer date.';
                    err.hidden = false;
                    dateInput.focus();
                    return;
                }
                if (!note.value.trim()) {
                    e.preventDefault();
                    err.textContent = 'A history note is required — it is logged with the transfer.';
                    err.hidden = false;
                    note.focus();
                }
            });
        }
    }

    // Adjust-quantity modal (secretary) — fills the real POST form.
    const adjustModal = document.getElementById('club-adjust-modal');
    if (adjustModal && body) {
        const nameEl = document.getElementById('adjust-asset-name');
        const itemIdInput = document.getElementById('adjust-item-id');
        const qtyInput = document.getElementById('adjust-quantity');
        const reason = document.getElementById('adjust-reason');
        const err = document.getElementById('adjust-error');
        const adjustForm = document.getElementById('club-adjust-form');

        body.querySelectorAll('[data-action="adjust"]').forEach(btn => {
            btn.addEventListener('click', () => {
                const target = btn.closest('tr');
                if (itemIdInput) itemIdInput.value = target.getAttribute('data-id') || '';
                if (nameEl) nameEl.textContent = target.getAttribute('data-name') || '';
                if (qtyInput) qtyInput.value = target.getAttribute('data-quantity') || '0';
                if (reason) reason.value = '';
                if (err) err.hidden = true;
            });
        });

        if (adjustForm) {
            adjustForm.addEventListener('submit', (e) => {
                const value = qtyInput ? qtyInput.value.trim() : '';
                const fail = (m) => { e.preventDefault(); err.textContent = m; err.hidden = false; };
                if (value === '' || !isFinite(Number(value)) || Number(value) < 0) return fail('Enter a quantity of 0 or more.');
                if (!reason || !reason.value.trim()) return fail('An adjustment reason is required — it is logged with the change.');
            });
        }
    }

    // Remove zero-stock record modal (secretary) — the button is disabled
    // while stock remains, so the POST only fires for empty records.
    const removeModal = document.getElementById('club-remove-modal');
    if (removeModal && body) {
        const nameEl = document.getElementById('remove-asset-name');
        const itemIdInput = document.getElementById('remove-item-id');

        body.querySelectorAll('[data-action="remove"]').forEach(btn => {
            btn.addEventListener('click', () => {
                const target = btn.closest('tr');
                if (itemIdInput) itemIdInput.value = target.getAttribute('data-id') || '';
                if (nameEl) nameEl.textContent = target.getAttribute('data-name') || '';
            });
        });
    }

    // Request-from-Division flow (treasurer) — validates, then real POST.
    const reqForm = document.getElementById('club-request-form');
    if (reqForm) {
        const err = document.getElementById('req-error');

        reqForm.addEventListener('submit', (e) => {
            const item = document.getElementById('req-item').value;
            const qtyVal = document.getElementById('req-qty').value.trim();
            const just = document.getElementById('req-just').value.trim();
            const fail = (m) => { e.preventDefault(); err.textContent = m; err.hidden = false; };
            err.hidden = true;
            if (!item || !qtyVal || !just) return fail('Item, quantity and reason are required.');
            const qty = Number(qtyVal);
            if (!isFinite(qty) || qty < 1) return fail('Quantity must be at least 1.');
        });
    }

    applyFilters();
});

}

/* ---- club/ledger ---- */
if (document.getElementById('club-ledger-body')) {

document.addEventListener('DOMContentLoaded', () => {
    const body = document.getElementById('club-ledger-body');
    const search = document.getElementById('club-ledger-search');
    const typeSel = document.getElementById('club-ledger-type');
    const statusSel = document.getElementById('club-ledger-status');
    const dateFrom = document.getElementById('club-ledger-date-from');
    const dateTo = document.getElementById('club-ledger-date-to');
    const countEl = document.querySelector('[data-ledger-count]');

    const applyFilters = () => {
        if (!body) return;
        const q = (search ? search.value.trim().toLowerCase() : '');
        const t = typeSel ? typeSel.value : '';
        const s = statusSel ? statusSel.value : '';
        const from = dateFrom ? dateFrom.value : '';
        const to = dateTo ? dateTo.value : '';
        let visible = 0;
        body.querySelectorAll('tr').forEach(row => {
            const d = row.getAttribute('data-date') || '';
            const okQ = !q || (row.getAttribute('data-search') || '').includes(q);
            const okT = !t || (row.getAttribute('data-type') || '') === t;
            const okS = !s || (row.getAttribute('data-status') || '') === s;
            const okFrom = !from || (d !== '' && d >= from);
            const okTo = !to || (d !== '' && d <= to);
            const show = okQ && okT && okS && okFrom && okTo;
            row.dataset.filterMatch = show ? 'true' : 'false';
            row.hidden = !show;
            if (show) visible += 1;
        });
        const emptyState = body.closest('section')?.querySelector('[data-empty-state]');
        if (emptyState) emptyState.classList.toggle('is-visible', visible === 0);
        if (countEl) countEl.textContent = visible + (visible === 1 ? ' transaction' : ' transactions');
        if (window.ynPager && typeof window.ynPager.update === 'function') {
            window.ynPager.update();
        }
    };
    [search, typeSel, statusSel, dateFrom, dateTo].forEach(el => {
        if (el) el.addEventListener('input', applyFilters);
        if (el) el.addEventListener('change', applyFilters);
    });
    document.querySelector('[data-ledger-apply]')?.addEventListener('click', applyFilters);
    document.querySelector('[data-ledger-reset]')?.addEventListener('click', () => {
        if (search) search.value = '';
        if (typeSel) typeSel.value = '';
        if (statusSel) statusSel.value = '';
        if (dateFrom) dateFrom.value = '';
        if (dateTo) dateTo.value = '';
        applyFilters();
    });
    applyFilters();

    const toast = document.getElementById('club-toast');
    let toastTimer = null;
    const showToast = (msg) => {
        if (!toast) return;
        toast.textContent = msg;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toast.hidden = true; }, 3500);
    };

    const parseRs = (text) => Number(String(text).replace(/[^0-9.]/g, '')) || 0;
    const fmtRs = (n) => 'Rs. ' + Math.round(n).toLocaleString('en-US');
    const pillFor = (kind, label) => {
        const s = document.createElement('span');
        s.className = 'dw-status dw-status--' + kind;
        s.textContent = label;
        return s;
    };

    // Log-transaction modal (treasurer) — validates, then real POST.
    const logModal = document.getElementById('club-log-modal');
    const form = document.getElementById('club-log-form');
    if (logModal && form && body) {
        const banner = document.getElementById('log-banner');
        const err = document.getElementById('log-error');
        const receipt = document.getElementById('log-receipt');
        const fileName = document.getElementById('log-file-name');

        receipt.addEventListener('change', () => {
            if (receipt.files.length) {
                fileName.textContent = 'Attached: ' + receipt.files[0].name;
                fileName.hidden = false;
                banner.hidden = true;
            } else {
                fileName.hidden = true;
            }
        });

        form.addEventListener('submit', (e) => {
            const amountVal = document.getElementById('log-amount').value.trim();
            const dateVal = document.getElementById('log-date').value;
            const desc = document.getElementById('log-desc').value.trim();
            const fail = (m) => { e.preventDefault(); err.textContent = m; err.hidden = false; };
            err.hidden = true;
            if (!amountVal || !dateVal || !desc) return fail('All fields are required.');
            const amount = Number(amountVal);
            if (!isFinite(amount) || amount <= 0) return fail('Amount must be a positive number.');
            if (!receipt.files.length) {
                e.preventDefault();
                banner.hidden = false;
                receipt.focus();
            }
        });
    }

    // Request-void modal (treasurer) — fills the real POST form.
    const voidModal = document.getElementById('club-void-modal');
    if (voidModal && body) {
        const descEl = document.getElementById('void-desc');
        const reason = document.getElementById('void-reason');
        const err = document.getElementById('void-error');
        const entryIdInput = document.getElementById('void-entry-id');
        const voidForm = document.getElementById('club-void-form');

        body.querySelectorAll('[data-action="void"]').forEach(btn => {
            btn.addEventListener('click', () => {
                const target = btn.closest('tr');
                if (entryIdInput) entryIdInput.value = target.getAttribute('data-id') || '';
                descEl.textContent = target.getAttribute('data-desc') || '';
                reason.value = '';
                err.hidden = true;
            });
        });

        if (voidForm) {
            voidForm.addEventListener('submit', (e) => {
                if (!reason.value.trim()) {
                    e.preventDefault();
                    err.textContent = 'Please give a reason — the Divisional Treasurer needs it to decide.';
                    err.hidden = false;
                    reason.focus();
                }
            });
        }
    }
});

}

/* ---- president ---- */
if (document.getElementById('president-members-empty')) {

document.addEventListener('DOMContentLoaded', () => {
    // Member review modal (president: full details, approve or reject with note).
    const list = document.getElementById('president-members-list');
    const modal = document.getElementById('member-review-modal');
    if (list && modal) {
        const titleEl = document.getElementById('mr-title');
        const detailsEl = document.getElementById('mr-details');
        const remarks = document.getElementById('mr-remarks');
        const err = document.getElementById('mr-error');
        const memberIdInput = document.getElementById('mr-member-id');
        const form = document.getElementById('president-review-form');
        const FIELDS = [
            ['Email', 'email'], ['Phone', 'phone'], ['Address', 'address'],
            ['NIC', 'nic'], ['Joined', 'joined'], ['Registered by', 'registered-by'],
        ];

        const close = () => { modal.hidden = true; modal.setAttribute('aria-hidden', 'true'); document.body.style.overflow = ''; document.body.classList.remove('dw-modal-open'); };
        modal.querySelectorAll('[data-modal-close]').forEach(b => b.addEventListener('click', close));
        modal.addEventListener('click', (e) => { if (e.target.classList.contains('dw-modal__backdrop')) close(); });

        list.querySelectorAll('[data-action="member-review"]').forEach(btn => {
            btn.addEventListener('click', () => {
                const target = btn.closest('.dw-record-card');
                if (memberIdInput) memberIdInput.value = target.getAttribute('data-id') || '';
                titleEl.textContent = target.getAttribute('data-name') || 'Review member';
                detailsEl.textContent = '';
                FIELDS.forEach(([label, key]) => {
                    const row = document.createElement('div');
                    row.className = 'dw-metric';
                    const lab = document.createElement('span');
                    lab.textContent = label;
                    const val = document.createElement('strong');
                    val.textContent = target.getAttribute('data-' + key) || '—';
                    row.appendChild(lab);
                    row.appendChild(val);
                    detailsEl.appendChild(row);
                });
                const mrImpact = document.getElementById('mr-impact');
                if (mrImpact) mrImpact.textContent = 'Approving adds them as a General Member of the club. Rejecting discards the application with your note.';
                remarks.value = '';
                err.hidden = true;
                modal.hidden = false;
                modal.setAttribute('aria-hidden', 'false');
                document.body.classList.add('dw-modal-open');
                document.body.style.overflow = 'hidden';
            });
        });

        let activeOverviewAction = 'approve';
        modal.querySelectorAll('[data-review-action]').forEach(btn => {
            const preview = () => {
                activeOverviewAction = btn.getAttribute('data-review-action') || 'approve';
                const mrImpact = document.getElementById('mr-impact');
                if (mrImpact) {
                    mrImpact.textContent = activeOverviewAction === 'reject'
                        ? 'Rejecting moves this registration to Rejected Registrations with your decision note.'
                        : 'Approving activates this applicant as a General Member of the club.';
                }
            };
            btn.addEventListener('mouseenter', preview);
            btn.addEventListener('focus', preview);
            btn.addEventListener('click', preview);
        });

        // Real POST to president/review; the server re-validates and reloads
        // with a flash. A failed POST never paints a simulated success.
        if (form) {
            form.addEventListener('submit', (e) => {
                if (!memberIdInput || !memberIdInput.value) {
                    e.preventDefault();
                    err.textContent = 'Invalid review request. Please try again.';
                    err.hidden = false;
                    return;
                }
                const decision = e.submitter?.value || activeOverviewAction;
                if (decision === 'reject' && !remarks.value.trim()) {
                    e.preventDefault();
                    err.textContent = 'Please add a note explaining the rejection.';
                    err.hidden = false;
                    remarks.focus();
                }
            });
        }
    }
});

}

/* ---- president/handover ---- */
if (document.getElementById('handover-confirm-open')) {

document.addEventListener('DOMContentLoaded', () => {
    const REGISTRY = JSON.parse(document.getElementById('handover-confirm-open')?.getAttribute('data-member-registry') || '[]');

    const toast = document.getElementById('club-toast');
    let toastTimer = null;
    const showToast = (msg) => {
        if (!toast) return;
        toast.textContent = msg;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toast.hidden = true; }, 3500);
    };

    let successor = null;

    // Step 1: verify successor identity (invalid → error + abort).
    const verifyForm = document.getElementById('handover-verify-form');
    const idInput = document.getElementById('handover-id');
    const idErr = document.getElementById('handover-id-error');
    const verifiedCard = document.getElementById('handover-verified');
    if (verifyForm) {
        verifyForm.addEventListener('submit', (e) => {
            e.preventDefault();
            const key = idInput.value.trim().toUpperCase();
            successor = null;
            verifiedCard.hidden = true;
            idErr.hidden = true;
            if (!key) {
                idErr.textContent = 'Enter a successor member ID.';
                idErr.hidden = false;
                return;
            }
            const hit = REGISTRY.find(m => String(m.id).toUpperCase() === key);
            if (!hit) {
                idErr.textContent = key + ' does not match any club member — handover aborted. Check the ID and try again.';
                idErr.hidden = false;
                return;
            }
            if (hit.current) {
                idErr.textContent = 'You cannot nominate yourself — handover aborted. Choose another member.';
                idErr.hidden = false;
                return;
            }
            if (hit.status !== 'Active') {
                idErr.textContent = hit.name + ' is not an active member (' + hit.status + ') — handover aborted.';
                idErr.hidden = false;
                return;
            }
            successor = hit;
            document.getElementById('handover-verified-name').textContent = hit.name + ' (' + hit.id + ')';
            document.getElementById('handover-verified-meta').textContent = hit.role + ' · ' + hit.status + ' member';
            verifiedCard.hidden = false;
            showToast(hit.name + ' verified as successor.');
        });
    }

    // Roster dropdown (search name/ID, empty shows everyone; picking fills + verifies).
    const searchInput = document.getElementById('handover-search');
    const dropList = document.getElementById('handover-roster-list');
    if (searchInput && dropList && verifyForm) {
        REGISTRY.forEach(m => {
            const opt = document.createElement('button');
            opt.type = 'button';
            opt.className = 'club-dropdown-option';
            opt.setAttribute('role', 'option');
            opt.setAttribute('data-search', (m.name + ' ' + m.id).toLowerCase());
            const nm = document.createElement('strong');
            nm.textContent = m.name;
            const meta = document.createElement('span');
            meta.textContent = m.id + ' · ' + m.role + ' · ' + m.status;
            opt.appendChild(nm);
            opt.appendChild(meta);
            opt.addEventListener('click', () => {
                idInput.value = m.id;
                searchInput.value = m.name;
                dropList.hidden = true;
                verifyForm.requestSubmit();
            });
            dropList.appendChild(opt);
        });
        const filterDrop = () => {
            const q = searchInput.value.trim().toLowerCase();
            dropList.querySelectorAll('.club-dropdown-option').forEach(o => {
                o.style.display = (!q || (o.getAttribute('data-search') || '').includes(q)) ? '' : 'none';
            });
        };
        searchInput.addEventListener('input', () => { dropList.hidden = false; filterDrop(); });
        searchInput.addEventListener('focus', () => { dropList.hidden = false; filterDrop(); });
        searchInput.addEventListener('keydown', (e) => { if (e.key === 'Escape') dropList.hidden = true; });
        document.addEventListener('click', (e) => {
            if (!e.target.closest('.club-combo')) dropList.hidden = true;
        });
    }

    // Step 2 + confirm modal.
    const modal = document.getElementById('handover-confirm-modal');
    const openBtn = document.getElementById('handover-confirm-open');
    const err = document.getElementById('handover-error');
    if (openBtn && modal) {
        const close = () => { modal.hidden = true; modal.setAttribute('aria-hidden', 'true'); document.body.style.overflow = ''; document.body.classList.remove('dw-modal-open'); };
        modal.querySelectorAll('[data-modal-close]').forEach(b => b.addEventListener('click', close));
        modal.addEventListener('click', (e) => { if (e.target.classList.contains('dw-modal__backdrop')) close(); });

        const allChecked = () => {
            const boxes = Array.from(document.querySelectorAll('#handover-checklist .club-check'));
            return boxes.every(b => b.checked);
        };

        openBtn.addEventListener('click', () => {
            err.hidden = true;
            if (!successor) {
                err.textContent = 'Verify a successor first (Step 1).';
                err.hidden = false;
                idInput.focus();
                return;
            }
            if (!allChecked()) {
                err.textContent = 'Complete the asset-freeze checklist first — every asset must be verified.';
                err.hidden = false;
                return;
            }
            document.getElementById('hc-successor-id').value = successor.id;
            document.getElementById('hc-checklist').value = JSON.stringify(
                Array.from(document.querySelectorAll('#handover-checklist .club-check:checked'))
                    .map((b) => b.getAttribute('data-item-id'))
                    .filter(Boolean)
            );
            document.getElementById('hc-summary').textContent =
                'You (outgoing President) → ' + successor.name + ' (#' + successor.id + ') as incoming President.';
            modal.hidden = false;
            modal.setAttribute('aria-hidden', 'false');
            document.body.classList.add('dw-modal-open');
            document.body.style.overflow = 'hidden';
        });
    }
});

}
