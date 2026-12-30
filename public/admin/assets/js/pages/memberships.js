/**
 * My Memberships page — the caller's own membership surface.
 *
 * Reads listProjects (the projects' names), listMyInvitations (the inbox, the
 * requests, the notices) and listMyProposals; the person's role in each project
 * comes with the page and after each change from members-badge.js
 * (QSMyMemberships). Writes acceptInvitation / declineInvitation / leaveProject /
 * requestToJoin / withdrawRequest / dismissNotice. Each is a global command open to
 * anybody signed in, so an account in no project gets a clean page, never 403
 * noise. Switching which project you EDIT is no command (the account door's
 * selectProject — QuickSiteAdmin.setSelectedProject).
 *
 * Built with QSDom.el + named _render* helpers (one Element each) per the
 * CLAUDE.md HTML-in-JS hygiene rule. No innerHTML string-glueing.
 * Static structure lives in templates/pages/memberships.php, which hands the
 * words this file reads (QSPanelWords, each by its key's whole path).
 */
(function () {
    'use strict';

    var CFG = window.QS_MEMBERSHIPS_CONFIG || {};
    var el = window.QSDom.el;
    var svgIcon = window.QSDom.svgIcon;
    var clearNode = window.QSDom.clear;

    var ICON_CHECK = 'M20 6L9 17l-5-5';
    var ICON_OUT = 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9';
    var ICON_BUILD = 'M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z';

    function api(cmd, method, body) {
        var admin = window.QuickSiteAdmin;
        if (!admin || typeof admin.apiRequest !== 'function') {
            return Promise.reject(new Error(QSPanelWords.t('common.adminUnavailable')));
        }
        return admin.apiRequest(cmd, method, body);
    }

    // The account door's selectProject, not a command — same {ok, status, data} shape as api(); its refusal is said
    // by doorSays().
    function selectProject(project) {
        var admin = window.QuickSiteAdmin;
        if (!admin || typeof admin.setSelectedProject !== 'function') {
            return Promise.reject(new Error(QSPanelWords.t('common.adminUnavailable')));
        }
        return admin.setSelectedProject(project);
    }

    function toast(message, type) {
        if (window.QuickSiteUtils && typeof window.QuickSiteUtils.showToast === 'function') {
            window.QuickSiteUtils.showToast(message, type || 'info');
        }
    }

    /**
     * A command's refusal in the panel's words, by its code (QuickSiteAPI.membershipSays()). `own` names the page's own
     * word for a code that says more here than the panel's one sentence for it.
     */
    function refusal(res, own) {
        return window.QuickSiteAPI.membershipSays(res, own);
    }

    /** Something about the person's memberships changed: members-badge.js asks for them again, and every list is read again and drawn with its answer. */
    function changed() {
        window.dispatchEvent(new CustomEvent('quicksite:memberships-changed'));
        return refreshAll();
    }

    // ============================================================
    // Small shared pieces
    // ============================================================

    function _renderNote(noteText) {
        return el('blockquote', { class: 'members-note', text: noteText });
    }

    function _renderMeta(parts) {
        var wrap = el('span', { class: 'members-row__meta' });
        parts.forEach(function (p) {
            if (p == null || p === '') return;
            if (wrap.childNodes.length > 0) {
                wrap.appendChild(el('span', { text: ' · ' }));
            }
            if (typeof p === 'string') wrap.appendChild(document.createTextNode(p));
            else wrap.appendChild(p);
        });
        return wrap;
    }

    /** A row's action with its word: kind 'primary', 'ghost', or 'danger' (a ghost red on hover, as the bin is: Leave, Decline). */
    function _renderActionBtn(label, iconD, kind, onClick) {
        var b = el('button', {
            class: 'admin-btn ' + (kind === 'danger' ? 'admin-btn--ghost admin-action--delete' : (kind === 'primary' ? 'admin-btn--primary' : 'admin-btn--ghost')),
            type: 'button',
            onclick: onClick,
        });
        if (iconD) b.appendChild(svgIcon(iconD, 14));
        b.appendChild(document.createTextNode(label));
        return b;
    }

    function _renderEmpty(text) {
        return el('div', { class: 'admin-empty members-empty', text: text });
    }

    /**
     * A word that holds elements (a role chip), as a row's chips line draws it: the word cut at its {name} parts
     * (QSPanelWords.parts), each piece of its text in a subtle span of its own, each element as it is.
     * @returns {Array<HTMLElement>}
     */
    function _renderSubtleParts(path, params) {
        var out = [];
        QSPanelWords.parts(path, params).forEach(function (part) {
            if (typeof part !== 'string') {
                out.push(part);
            } else if (part.trim() !== '') {
                out.push(el('span', { class: 'members-row__subtle', text: part.trim() }));
            }
        });
        return out;
    }

    /**
     * The zero-membership empty state.
     *
     * Three ways out of an account that belongs to nothing: accept an
     * invitation (the inbox below), ask to join (the form below), or make your
     * own project - the only one that needs nobody else's cooperation. The page
     * gives its address only to someone who may create one (createProject).
     *
     * It LINKS to the dashboard rather than repeating the create modal here: a
     * second copy of that form would be a second source of truth.
     *
     * @returns {HTMLElement} ONE .admin-empty
     */
    function _renderProjectsEmpty() {
        var children = [el('p', { text: QSPanelWords.t('memberships.myProjects.empty') })];
        if (CFG.createUrl) {
            children.push(el('a', {
                class: 'admin-btn admin-btn--primary members-empty__cta',
                href: CFG.createUrl,
                text: QSPanelWords.t('memberships.myProjects.createCta')
            }));
        }
        return el('div', { class: 'admin-empty members-empty' }, children);
    }

    function _renderRow(mainChildren, actionButtons) {
        var main = el('div', { class: 'members-row__main' }, mainChildren);
        var actions = el('div', { class: 'members-row__actions' }, actionButtons);
        return el('div', { class: 'members-row' }, [main, actions]);
    }

    /**
     * A question in the panel's one confirm (QuickSiteUtils.confirm): its title, what it shows (body), Cancel and the
     * verb. `act` runs on the verb with the question open: true closes it, {ok: false, message} keeps it open showing
     * those words. Answers whether it was done.
     */
    function ask(title, body, verb, danger, act) {
        return QuickSiteUtils.confirm('', {
            title: title,
            body: body,
            confirmText: verb,
            type: danger ? 'danger' : 'info',
            action: act,
        });
    }

    /** A command's answer as a question's action wants it: true, or its refusal kept in the question (refusal()). */
    function answered(res, own) {
        return res && res.ok ? true : { ok: false, message: refusal(res, own) };
    }

    function setCount(chipId, n) {
        var chip = document.getElementById(chipId);
        if (!chip) return;
        chip.textContent = String(n);
        chip.hidden = n === 0;
    }

    // ============================================================
    // My projects
    // ============================================================

    // The names of the person's own projects, by id, as listProjects answered them last.
    var myNames = {};

    /**
     * "Name #id" (QuickSiteAdmin.projectLabel). A row says the name of a project
     * the person does not belong to, as they may know it: one they only asked to
     * join comes with its id as its name, and shows as its id alone. Of their own
     * projects a row says the id, and the list of projects its name.
     */
    function projectLabel(id, name) {
        return window.QuickSiteAdmin.projectLabel(id, name || myNames[id]);
    }

    /** A row's star toggle: the panel's (QuickSiteAdmin.syncStarToggle / bindStarToggle); none where no stars are kept. */
    function _renderStarToggle(projectId) {
        if (!window.QuickSiteAdmin.keepsStars()) return null;
        var star = el('button', { class: 'admin-btn admin-btn--ghost admin-project-star', type: 'button' });
        window.QuickSiteAdmin.syncStarToggle(star, projectId);
        window.QuickSiteAdmin.bindStarToggle(star);
        return star;
    }

    /** One of the person's projects. `mine`: what their memberships say of it, or undefined when nobody told; then no role is shown, and no way to leave. */
    function _renderProjectRow(p, mine) {
        var isOwned = !!mine && mine.is_owner === true;
        var isEditing = p.project === CFG.editedProject;

        var title = el('span', { class: 'members-row__title' }, [
            _renderStarToggle(p.project),
            el('strong', { text: projectLabel(p.project, p.name) }),
        ]);
        var chips = el('span', { class: 'members-row__chips' }, [
            mine ? QuickSiteUtils.roleChip(mine.role) : null,
            isOwned ? el('span', { class: 'members-chip members-chip--owned', text: QSPanelWords.t('memberships.myProjects.ownedChip') }) : null,
            isEditing ? el('span', { class: 'members-chip members-chip--editing', text: QSPanelWords.t('memberships.myProjects.editingChip') }) : null,
        ]);

        var actions = [];
        if (!isEditing) {
            actions.push(QSControls.edit(QSPanelWords.t('memberships.myProjects.editBtn'), function (e) {
                onEditProject(p.project, e.currentTarget);
            }, { focusKey: 'project-edit:' + p.project }));
        }
        // Per-project route to the builds page, for the projects whose builds the
        // caller may read.
        if (window.QuickSiteAdmin.canRunIn(p.project, 'getBuild')) {
            actions.push(_renderActionBtn(QSPanelWords.t('memberships.myProjects.buildsBtn'), ICON_BUILD, 'ghost', function () {
                onOpenBuilds(p.project, isEditing, this);
            }));
        }
        if (mine && !isOwned) {
            actions.push(_renderActionBtn(QSPanelWords.t('memberships.myProjects.leaveBtn'), ICON_OUT, 'danger', function () {
                onLeaveProject(p.project, p.name);
            }));
        }
        return _renderRow([title, chips], actions);
    }

    // The last list drawn, so a star set anywhere on the page re-orders the rows.
    var shownProjects = [];
    var shownMine = {};

    /** My projects, starred ones first (listProjects answers them by name), each with what my memberships say of it (`mine`, by id). */
    function renderProjects(projects, mine) {
        shownProjects = projects;
        shownMine = mine;
        var root = document.getElementById('memberships-projects');
        clearNode(root);
        if (!projects.length) {
            root.appendChild(_renderProjectsEmpty());
            return;
        }
        window.QuickSiteAdmin.starredFirst(projects, function (p) { return p.project; })
            .forEach(function (p) { root.appendChild(_renderProjectRow(p, mine[p.project])); });
    }
    document.addEventListener('quicksite:stars-changed', function () {
        if (shownProjects.length) renderProjects(shownProjects, shownMine);
    });

    function onEditProject(project, btn) {
        if (btn) btn.disabled = true;
        selectProject(project).then(function (res) {
            if (res && res.ok) {
                // Cache-busted navigation (not reload()) — same bfcache-safe
                // pattern as the header picker and the dashboard switch.
                window.location.href = window.location.pathname + '?t=' + Date.now();
            } else {
                if (btn) btn.disabled = false;
                toast(window.QuickSiteAPI.doorSays(res), 'error');
            }
        });
    }

    /**
     * Open the builds page FOR THIS ROW'S PROJECT.
     *
     * The builds page acts on the edited project, so a row that is not the
     * edited one has to switch first — the same panel-state write the Edit
     * button uses. Switching only to land on a page the user did not ask for would be
     * a surprise, which is why the navigation goes straight to builds rather
     * than reloading this page.
     */
    function onOpenBuilds(project, isEditing, btn) {
        var url = CFG.buildsUrl || 'builds';
        if (isEditing) {
            window.location.href = url;
            return;
        }
        if (btn) btn.disabled = true;
        selectProject(project).then(function (res) {
            if (res && res.ok) {
                window.location.href = url;
            } else {
                if (btn) btn.disabled = false;
                toast(window.QuickSiteAPI.doorSays(res), 'error');
            }
        });
    }

    function onLeaveProject(project, name) {
        ask(
            QSPanelWords.t('memberships.myProjects.leaveTitle'),
            [el('p', { text: QSPanelWords.t('memberships.myProjects.leaveConfirm', { project: projectLabel(project, name) }) })],
            QSPanelWords.t('memberships.myProjects.leaveBtn'), true,
            async function () {
                var res = await api('leaveProject', 'DELETE', { project: project });
                if (!res || !res.ok) {
                    // The list said something else than the project does: it is read again.
                    await changed();
                    return answered(res, {
                        'member.owner_immutable': 'memberships.myProjects.ownerCannotLeave',
                        'member.not_found': 'memberships.myProjects.notMember',
                    });
                }
                window.QuickSiteAdmin.setPendingMessage(QSPanelWords.t('memberships.myProjects.leftMsg'), 'success');
                // Leaving changes the caller's SERVER-computed permission set
                // (nav links, PAGE_PERMISSIONS, the project picker) — reading the
                // lists again leaves stale tabs that only correct themselves on
                // the next click. Reload instead; no changed() first
                // (its fetches would be cancelled by the reload).
                window.location.href = window.location.pathname + '?t=' + Date.now();
                return true;
            }
        );
    }

    // ============================================================
    // Invitation inbox
    // ============================================================

    function _renderInviteRow(inv) {
        var main = [
            el('span', { class: 'members-row__title' }, [
                el('strong', { text: projectLabel(inv.project, inv.project_name) }),
            ]),
            el('span', { class: 'members-row__chips' },
                _renderSubtleParts('memberships.inbox.offeredRole', { role: QuickSiteUtils.roleChip(inv.role) })),
            _renderMeta([
                inv.invited_by ? QSPanelWords.t('memberships.inbox.invitedBy', { name: inv.invited_by.name || inv.invited_by.user_id }) : null,
                inv.sponsored_by ? QSPanelWords.t('memberships.inbox.proposedBy', { name: inv.sponsored_by.name || inv.sponsored_by.user_id }) : null,
                inv.at || null,
            ]),
        ];
        if (inv.note) main.push(_renderNote(inv.note));
        return _renderRow(main, [
            _renderActionBtn(QSPanelWords.t('memberships.inbox.accept'), ICON_CHECK, 'primary', function () { onAccept(inv); }),
            _renderActionBtn(QSPanelWords.t('memberships.inbox.decline'), null, 'danger', function () { onDecline(inv); }),
        ]);
    }

    function renderInbox(invitations) {
        var root = document.getElementById('memberships-inbox');
        clearNode(root);
        setCount('memberships-inbox-count', invitations.length);
        if (!invitations.length) {
            root.appendChild(_renderEmpty(QSPanelWords.t('memberships.inbox.empty')));
            return;
        }
        // What whoever accepts is told, where they do it: the one sentence the server chose for this installation.
        root.appendChild(el('div', { class: 'members-row' }, [
            el('p', { class: 'admin-hint', text: QSPanelWords.t(CFG.trustWord) }),
        ]));
        invitations.forEach(function (inv) { root.appendChild(_renderInviteRow(inv)); });
    }

    function onAccept(inv) {
        api('acceptInvitation', 'POST', { project: inv.project }).then(function (res) {
            if (res && res.ok) {
                openAcceptedProject(inv);
                return;
            }
            toast(refusal(res), res && res.status === 409 ? 'warning' : 'error');
            changed();
        });
    }

    /**
     * An accepted invitation opens its project: whoever just said yes to a project expects
     * to be on it, and every page acts on the edited project, so staying on the previous one
     * reads as working on the new one. The same selected-project write and cache-busted
     * navigation as Edit this project, with the message carried across the reload. Should
     * the write fail the membership still stands: the page stays where it is, and the new
     * row offers Edit this project.
     */
    function openAcceptedProject(inv) {
        function stayHere() {
            toast(QSPanelWords.t('memberships.inbox.acceptedMsg'), 'success');
            changed();
        }
        selectProject(inv.project).then(function (res) {
            if (!res || !res.ok) {
                stayHere();
                return;
            }
            window.QuickSiteAdmin.setPendingMessage(QSPanelWords.t('memberships.inbox.acceptedOpenedMsg',
                { project: projectLabel(inv.project, inv.project_name) }), 'success');
            window.location.href = window.location.pathname + '?t=' + Date.now();
        }, stayHere);
    }

    function onDecline(inv) {
        ask(
            QSPanelWords.t('memberships.inbox.declineTitle'),
            [el('p', { text: projectLabel(inv.project, inv.project_name) + ' — ' + (inv.role ? QuickSiteUtils.roleName(inv.role) : '') })],
            QSPanelWords.t('memberships.inbox.decline'), true,
            async function () {
                var res = await api('declineInvitation', 'POST', { project: inv.project });
                await changed();
                if (!res || !res.ok) return answered(res);
                toast(QSPanelWords.t('memberships.inbox.declinedMsg'), 'success');
                return true;
            }
        );
    }

    // ============================================================
    // My join requests
    // ============================================================

    function _renderRequestRow(req) {
        var main = [
            el('span', { class: 'members-row__title' }, [el('strong', { text: projectLabel(req.project, req.project_name) })]),
            _renderMeta([req.at || null]),
        ];
        if (req.note) main.push(_renderNote(req.note));
        var named = { project: projectLabel(req.project, req.project_name) };
        return _renderRow(main, [
            QSControls.bin(QSPanelWords.t('memberships.requests.withdrawOf', named), function () {
                onWithdraw(req.project, null, QSPanelWords.t('memberships.requests.withdrawnMsg'),
                    QSPanelWords.t('memberships.requests.withdrawTitle', named));
            }, { focusKey: 'request-withdraw:' + req.project }),
        ]);
    }

    function renderRequests(requests) {
        var root = document.getElementById('memberships-requests');
        clearNode(root);
        setCount('memberships-requests-count', requests.length);
        if (!requests.length) {
            root.appendChild(_renderEmpty(QSPanelWords.t('memberships.requests.empty')));
            return;
        }
        requests.forEach(function (r) { root.appendChild(_renderRequestRow(r)); });
    }

    /** Withdraw a request or a proposal, asked first (`question` names it): a refusal stays in the question. */
    function onWithdraw(project, userId, doneMsg, question) {
        var body = { project: project };
        if (userId) body.user_id = userId;
        return ask(question, [el('p', { text: QSPanelWords.t('memberships.requests.withdrawText') })],
            QSPanelWords.t('memberships.requests.withdraw'), true, async function () {
            var res = await api('withdrawRequest', 'DELETE', body);
            await changed();
            if (!res || !res.ok) return answered(res);
            toast(doneMsg, 'success');
            return true;
        });
    }

    // ============================================================
    // My proposals (sponsor lane)
    // ============================================================

    function _renderProposalRow(pr) {
        var statusText = QSPanelWords.t(pr.status === 'awaiting_answer'
            ? 'memberships.proposals.awaitingAnswer'
            : 'memberships.proposals.pendingValidation');
        var main = [
            el('span', { class: 'members-row__title' }, [
                el('strong', { text: (pr.user && (pr.user.name || pr.user.user_id)) || '?' }),
                el('span', { class: 'members-row__subtle', text: QSPanelWords.t('memberships.proposals.for', { project: projectLabel(pr.project, pr.project_name) }) }),
            ]),
            el('span', { class: 'members-row__chips' }, [
                QuickSiteUtils.roleChip(pr.role),
                el('span', { class: 'members-chip members-chip--status', text: statusText }),
            ]),
            _renderMeta([pr.at || null]),
        ];
        if (pr.note) main.push(_renderNote(pr.note));
        var actions = [];
        if (pr.status === 'pending_validation') {
            var named = { name: (pr.user && (pr.user.name || pr.user.user_id)) || '?', project: projectLabel(pr.project, pr.project_name) };
            actions.push(QSControls.bin(QSPanelWords.t('memberships.proposals.withdrawOf', named), function () {
                onWithdraw(pr.project, pr.user ? pr.user.user_id : null, QSPanelWords.t('memberships.proposals.withdrawnMsg'),
                    QSPanelWords.t('memberships.proposals.withdrawTitle', named));
            }, { focusKey: 'proposal-withdraw:' + pr.project + '/' + (pr.user ? pr.user.user_id : '') }));
        }
        return _renderRow(main, actions);
    }

    function renderProposals(proposals) {
        var root = document.getElementById('memberships-proposals');
        clearNode(root);
        setCount('memberships-proposals-count', proposals.length);
        if (!proposals.length) {
            root.appendChild(_renderEmpty(QSPanelWords.t('memberships.proposals.empty')));
            return;
        }
        proposals.forEach(function (p) { root.appendChild(_renderProposalRow(p)); });
    }

    // ============================================================
    // Notices
    // ============================================================

    // A notice's chip: its words by status. `approved` (your own join request, accepted) is
    // the one that is good news; dismissing it, or `role_changed` (someone else changed your
    // role), leaves the membership as it is. `proposal_refused`: somebody the person proposed was
    // refused. A project can hold several at once: one row each, one for each person proposed.
    var NOTICE_LABEL_KEYS = {
        refused: 'memberships.notices.statusRefused',
        removed: 'memberships.notices.statusRemoved',
        deleted: 'memberships.notices.statusDeleted',
        approved: 'memberships.notices.statusApproved',
        role_changed: 'memberships.notices.statusRoleChanged',
        proposal_refused: 'memberships.notices.statusProposalRefused',
    };

    /** A role notice's two roles: "from <old> to <new>", one word with the two chips in it. @returns {HTMLElement} */
    function _renderRoleChange(n) {
        return el('span', { class: 'members-row__chips' },
            _renderSubtleParts('memberships.notices.roleChange', { from: QuickSiteUtils.roleChip(n.from), to: QuickSiteUtils.roleChip(n.to) }));
    }

    /** The approved notice's role, the one given: "with the role <role>", one word with the chip in it. @returns {HTMLElement} */
    function _renderApprovedRole(n) {
        return el('span', { class: 'members-row__chips' },
            _renderSubtleParts('memberships.notices.approvedRole', { role: QuickSiteUtils.roleChip(n.role) }));
    }

    function _renderNoticeRow(n) {
        // A status the table does not name shows a deleted project's words.
        var statusKey = NOTICE_LABEL_KEYS[n.status] || 'memberships.notices.statusDeleted';
        var statusLabel = QSPanelWords.t(statusKey);
        var main = [
            el('span', { class: 'members-row__title' }, [
                el('span', { class: 'members-chip members-chip--' + n.status, text: statusLabel }),
                el('strong', { class: 'members-row__notice-name', text: projectLabel(n.project, n.project_name) }),
            ]),
        ];
        if (n.status === 'role_changed') main.push(_renderRoleChange(n));
        if (n.status === 'approved' && n.role) main.push(_renderApprovedRole(n));
        if (n.status === 'proposal_refused' && n.user) {
            main.push(el('span', { class: 'members-row__subtle', text: QSPanelWords.t('memberships.notices.proposed', { name: n.user.name || n.user.user_id }) }));
        }
        main.push(_renderMeta([
            n.by ? QSPanelWords.t('memberships.notices.changedBy', { name: n.by.name || n.by.user_id }) : null,
            n.at || null,
        ]));
        if (n.note) {
            main.push(el('span', { class: 'members-row__subtle', text: QSPanelWords.t('memberships.notices.reason') }));
            main.push(_renderNote(n.note));
        }
        return _renderRow(main, [
            _renderActionBtn(QSPanelWords.t('memberships.notices.dismiss'), ICON_CHECK, 'ghost', function () { onDismiss(n); }),
        ]);
    }

    function renderNotices(notices) {
        var root = document.getElementById('memberships-notices');
        clearNode(root);
        setCount('memberships-notices-count', notices.length);
        if (!notices.length) {
            root.appendChild(_renderEmpty(QSPanelWords.t('memberships.notices.empty')));
            return;
        }
        var changes = [];
        notices.forEach(function (n) {
            var row = _renderNoticeRow(n);
            root.appendChild(row);
            if (n.status === 'role_changed') changes.push({ project: n.project, row: row });
        });
        if (!changes.length) return;

        // Measure after drawing. Each answer belongs to the rows it was asked for.
        QuickSiteAPI.fetchSpaceUsage().then(function (usage) {
            if (!usage?.quota?.configured || !usage.quota.over) return;
            var charged = new Set(usage.projects.map(function (p) { return p.project; }));
            changes.forEach(function (change) {
                if (!charged.has(change.project) || !root.contains(change.row)) return;
                change.row.querySelector('.members-row__main').appendChild(
                    el('span', { class: 'members-row__subtle', text: QSPanelWords.t('memberships.notices.overLimit') }));
            });
        }, function () { /* A failed measurement leaves the notices as drawn. */ });
    }

    /** Dismiss one notice, named by its kind and, for a refused proposal, by the person proposed: a project can hold several at once. */
    function onDismiss(n) {
        var body = { project: n.project, notice: n.status };
        if (n.status === 'proposal_refused' && n.user) body.user_id = n.user.user_id;
        api('dismissNotice', 'DELETE', body).then(function (res) {
            if (res && res.ok) {
                toast(QSPanelWords.t('memberships.notices.dismissedMsg'), 'success');
            } else {
                toast(refusal(res), 'error');
            }
            changed();
        });
    }

    // ============================================================
    // Request to join
    // ============================================================

    // The refusals that say something else to whoever asks than to whoever invites somebody.
    var REQUEST_REFUSALS = {
        'member.already_exists': 'memberships.request.errAlreadyMember',
        'invitation.already_pending': 'memberships.request.errAlreadyInvited',
        'validation.invalid_format': 'memberships.request.errNoId',
    };

    function onSendJoinRequest() {
        var projectInput = document.getElementById('request-project-id');
        var noteInput = document.getElementById('request-note');
        var btn = document.getElementById('btn-send-join-request');
        // The id as shown after the name ("Name #id"): with or without its #.
        // The server strips it too.
        var project = projectInput.value.trim().replace(/^#\s*/, '');
        var note = noteInput.value.trim();
        if (!project) { projectInput.focus(); return; }
        if (!note) { toast(QSPanelWords.t('memberships.request.noteRequired'), 'warning'); noteInput.focus(); return; }

        btn.disabled = true;
        api('requestToJoin', 'POST', { project: project, note: note }).then(function (res) {
            btn.disabled = false;
            if (res && res.ok) {
                toast(QSPanelWords.t('memberships.request.sentMsg'), 'success');
                projectInput.value = '';
                noteInput.value = '';
                changed();
                return;
            }
            toast(refusal(res, REQUEST_REFUSALS), 'warning');
            // What it names (an invitation, a notice, a request) may have come since the page was drawn.
            changed();
        });
    }

    // ============================================================
    // Load + init
    // ============================================================

    /** Draw one list from the answer it is in: its rows by `render`, or why it could not be read, where they would be. */
    function drawFrom(res, listId, render) {
        if (res && res.ok && res.data && res.data.data) {
            render(res.data.data);
            return;
        }
        var root = document.getElementById(listId);
        clearNode(root);
        setCount(listId + '-count', 0);
        root.appendChild(_renderEmpty(refusal(res)));
    }

    /**
     * Read every list again and draw it: a promise of all drawn. They are drawn together, since a notice and a proposal
     * take their project's name from the list of projects. The focus, when it was in the page, goes to the control that
     * took its place.
     */
    function refreshAll() {
        var main = document.querySelector('.admin-main');
        var focusBack = main && main.contains(document.activeElement) ? window.QSDom.rememberFocus() : null;
        return Promise.all([
            api('listProjects', 'GET'),
            window.QSMyMemberships,
            api('listMyInvitations', 'GET'),
            api('listMyProposals', 'GET'),
        ]).then(function (answers) {
            var mine = answers[1];
            drawFrom(answers[0], 'memberships-projects', function (d) {
                myNames = {};
                d.projects.forEach(function (p) { myNames[p.project] = p.name; });
                renderProjects(d.projects, mine);
            });
            drawFrom(answers[2], 'memberships-inbox', function (d) { renderInbox(d.invitations || []); });
            drawFrom(answers[2], 'memberships-requests', function (d) { renderRequests(d.requests || []); });
            drawFrom(answers[2], 'memberships-notices', function (d) { renderNotices(d.notices || []); });
            drawFrom(answers[3], 'memberships-proposals', function (d) { renderProposals(d.proposals || []); });
        }).catch(function () { /* a request that could not be sent leaves the lists as they were */ }).then(function () {
            if (focusBack) focusBack.restore();
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var sendBtn = document.getElementById('btn-send-join-request');
        if (sendBtn) sendBtn.addEventListener('click', onSendJoinRequest);
        refreshAll();
    });
})();
