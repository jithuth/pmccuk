@extends('layouts.admin')

@section('page_title', 'Festive & Celebration WhatsApp Invites')

@section('styles')
<style>
    .festive-hero {
        background: linear-gradient(135deg, #064e3b 0%, #0f172a 100%);
        border-radius: 1rem;
        padding: 1.35rem 1.5rem;
        color: #fff;
        box-shadow: 0 10px 25px rgba(15, 23, 42, 0.14);
    }
    .kpi-pill {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 0.85rem;
        padding: 0.8rem 1rem;
        box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
    }
    .member-click-btn {
        background: #f0fdf4;
        border: 1px solid #bbf7d0;
        color: #166534;
        font-weight: 700;
        border-radius: 0.6rem;
        padding: 0.35rem 0.7rem;
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        cursor: pointer;
        transition: all 0.15s ease;
        text-align: left;
    }
    .member-click-btn:hover {
        background: #16a34a;
        border-color: #15803d;
        color: #fff;
        transform: translateY(-1px);
        box-shadow: 0 4px 10px rgba(22, 163, 74, 0.25);
    }
    .member-click-btn.is-sent {
        background: #ecfdf5;
        border-color: #6ee7b7;
        color: #047857;
    }
    .member-click-btn.is-revoked {
        background: #fff7ed;
        border-color: #fed7aa;
        color: #c2410c;
    }
    .member-click-btn.is-failed {
        background: #fef2f2;
        border-color: #fecaca;
        color: #b91c1c;
    }
    .var-chip {
        cursor: pointer;
        user-select: none;
        font-size: 11px;
        padding: 2px 8px;
        border-radius: 999px;
        background: #f1f5f9;
        border: 1px solid #cbd5e1;
        color: #334155;
        font-weight: 600;
    }
    .var-chip:hover {
        background: #0f172a;
        color: #fff;
    }
</style>
@endsection

@section('content')
@php
    $counts = ['total' => count($directoryMembers), 'sent' => 0, 'pending' => 0, 'failed' => 0, 'revoked' => 0];
    foreach ($directoryMembers as $dm) {
        $st = $dm['status'] ?? 'pending';
        if (isset($counts[$st])) {
            $counts[$st]++;
        } else {
            $counts['pending']++;
        }
    }
    $waConnected = !empty($status['connected']);
    $pct = $counts['total'] > 0 ? round(($counts['sent'] / $counts['total']) * 100) : 0;
@endphp

<div class="container-fluid py-2">
    <!-- Top Hero & Campaign Switcher -->
    <div class="festive-hero mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <span class="badge {{ $waConnected ? 'bg-success' : 'bg-danger' }} rounded-pill px-2.5 py-1">
                        <i class="fas fa-circle me-1" style="font-size:8px;"></i>
                        {{ $waConnected ? 'WhatsApp Connected' : 'WhatsApp Disconnected' }}
                    </span>
                    <span class="badge bg-warning text-dark rounded-pill px-2.5 py-1">One-by-One Click-to-Send</span>
                </div>
                <h4 class="fw-bold mb-1 text-white">
                    <i class="fas fa-gift text-warning me-2"></i>Festival & Celebration WhatsApp Invitations
                </h4>
                <p class="text-white-50 small mb-0">
                    Compose your festive greeting + flyer once, then click any member's name below to send a personalized invite one at a time. Revoke messages + all attachments anytime.
                </p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="{{ route('admin.whatsapp.index') }}" class="btn btn-sm btn-outline-light rounded-pill px-3">
                    <i class="fas fa-arrow-left me-1"></i> WhatsApp Hub
                </a>
                @if($activeCampaign)
                <button type="button" id="btnRevokeAllCampaign"
                    class="btn btn-sm btn-danger rounded-pill px-3 fw-bold shadow-sm"
                    onclick="revokeAllCampaignMessages()">
                    <i class="fas fa-undo-alt me-1"></i> Revoke All Sent (Msg + Attachments)
                </button>
                @endif
            </div>
        </div>
    </div>

    <!-- Campaign Selector & Progress Strip -->
    <div class="card border-0 shadow-sm rounded-4 mb-3">
        <div class="card-body py-3">
            <div class="row g-3 align-items-center">
                <div class="col-lg-5">
                    <label class="form-label small fw-bold text-muted mb-1">Active Celebration Campaign</label>
                    <div class="d-flex gap-2">
                        <select id="campaignSwitcher" class="form-select form-select-sm" onchange="switchCampaign(this.value)">
                            <option value="">+ Create New Festive Campaign</option>
                            @foreach($campaigns as $c)
                                <option value="{{ $c->id }}" {{ ($activeCampaign && $activeCampaign->id === $c->id) ? 'selected' : '' }}>
                                    {{ $c->title }} ({{ $c->sent_count }}/{{ $c->total_recipients }} sent • {{ $c->created_at->format('d M Y') }})
                                </option>
                            @endforeach
                        </select>
                        <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-bs-toggle="collapse" data-bs-target="#composerCollapse">
                            <i class="fas fa-edit me-1"></i> Edit / Flyer
                        </button>
                        @if($activeCampaign)
                        <button type="button" class="btn btn-sm btn-outline-danger text-nowrap" onclick="deleteCampaign({{ $activeCampaign->id }})" title="Delete campaign">
                            <i class="fas fa-trash"></i>
                        </button>
                        @endif
                    </div>
                </div>
                <div class="col-lg-7">
                    <div class="row g-2 text-center">
                        <div class="col-3">
                            <div class="kpi-pill py-2">
                                <div class="small text-muted fw-bold">TOTAL</div>
                                <div class="fs-5 fw-bold text-dark" id="statTotal">{{ $counts['total'] }}</div>
                            </div>
                        </div>
                        <div class="col-3">
                            <div class="kpi-pill py-2">
                                <div class="small text-muted fw-bold">PENDING</div>
                                <div class="fs-5 fw-bold text-warning" id="statPending">{{ $counts['pending'] }}</div>
                            </div>
                        </div>
                        <div class="col-3">
                            <div class="kpi-pill py-2">
                                <div class="small text-muted fw-bold">SENT</div>
                                <div class="fs-5 fw-bold text-success" id="statSent">{{ $counts['sent'] }}</div>
                            </div>
                        </div>
                        <div class="col-3">
                            <div class="kpi-pill py-2">
                                <div class="small text-muted fw-bold">REVOKED / FAIL</div>
                                <div class="fs-5 fw-bold text-danger" id="statRevokedFail">{{ $counts['revoked'] + $counts['failed'] }}</div>
                            </div>
                        </div>
                    </div>
                    <div class="progress mt-2" style="height: 7px;">
                        <div id="campaignProgressBar" class="progress-bar bg-success" role="progressbar" style="width: {{ $pct }}%;"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Collapsible Festive Message & Attachments Composer -->
    <div class="collapse {{ !$activeCampaign ? 'show' : '' }}" id="composerCollapse">
        <div class="card border-0 shadow-sm rounded-4 mb-3">
            <div class="card-header bg-white border-bottom py-2.5 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold text-dark">
                    <i class="fas fa-sliders-h text-success me-2"></i>Festive Invitation Message & Attachments Setup
                </h6>
                <span class="small text-muted">Save campaign before clicking member names below</span>
            </div>
            <div class="card-body">
                <form id="formFestiveCampaign" enctype="multipart/form-data">
                    @csrf
                    <input type="hidden" name="campaign_id" id="festiveCampaignId" value="{{ $activeCampaign?->id }}">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label small fw-bold">Celebration / Event Title <span class="text-danger">*</span></label>
                            <input type="text" name="title" id="festiveTitle" class="form-control form-control-sm"
                                placeholder="e.g. PMCC Christmas & New Year Celebration 2026"
                                value="{{ $activeCampaign?->title ?? 'PMCC Festival Celebration Invite' }}" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Recipient Directory Source</label>
                            <select name="source" id="festiveSource" class="form-select form-select-sm" {{ $activeCampaign ? 'disabled' : '' }}>
                                <option value="members" {{ $source === 'members' ? 'selected' : '' }}>Active Members</option>
                                <option value="attendees" {{ $source === 'attendees' ? 'selected' : '' }}>Approved Event Attendees</option>
                                <option value="students" {{ $source === 'students' ? 'selected' : '' }}>Student Members</option>
                                <option value="executives" {{ $source === 'executives' ? 'selected' : '' }}>Executive Committee</option>
                            </select>
                            @if($activeCampaign)
                                <input type="hidden" name="source" value="{{ $source }}">
                            @endif
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Load Saved WhatsApp Template</label>
                            <select id="festiveTemplateSelect" class="form-select form-select-sm" onchange="applyFestiveTemplate(this.value)">
                                <option value="">-- Choose a Template (Optional) --</option>
                                @foreach($templates as $tpl)
                                    <option value="{{ $tpl->id }}"
                                        data-body="{{ $tpl->body }}"
                                        data-footer="{{ $tpl->footer }}"
                                        data-buttons='@json($tpl->buttons ?: [])'>
                                        [{{ strtoupper($tpl->category) }}] {{ $tpl->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-lg-7">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label small fw-bold mb-0">Personalized Message Body <span class="text-danger">*</span></label>
                                <div class="d-flex gap-1 flex-wrap">
                                    <span class="var-chip" onclick="insertFestiveVar('{name}')">{name}</span>
                                    <span class="var-chip" onclick="insertFestiveVar('{first_name}')">{first_name}</span>
                                    <span class="var-chip" onclick="insertFestiveVar('{membership_id}')">{membership_id}</span>
                                    <span class="var-chip" onclick="insertFestiveVar('{phone}')">{phone}</span>
                                    <span class="var-chip" onclick="insertFestiveVar('{year}')">{year}</span>
                                </div>
                            </div>
                            <textarea name="message" id="festiveMessage" rows="6" class="form-control font-monospace small" required
                                placeholder="Dear {name},&#10;&#10;You and your family are warmly invited to celebrate with PMCC-UK!">{{ $activeCampaign?->message ?? "Dear {name},\n\nWarm festive greetings from Plymouth Malayalee Community Club (PMCC-UK)! 🎉\n\nYou and your family are warmly invited to join our upcoming celebration. Please find the event details attached.\n\nWarm regards,\nPMCC-UK Executive Committee" }}</textarea>
                        </div>

                        <div class="col-lg-5">
                            <div class="p-3 bg-light rounded-3 border h-100">
                                <h6 class="fw-bold small text-dark mb-2"><i class="fas fa-paperclip text-primary me-1"></i> Festive Attachments (Sent & Revocable Together)</h6>
                                <div class="mb-2">
                                    <label class="form-label small fw-bold mb-1">Upload Festival Flyer Image(s)</label>
                                    <input type="file" name="images[]" id="festiveImages" class="form-control form-control-sm" accept="image/*" multiple>
                                    @if(!empty($activeCampaign?->attachments['images']))
                                        <div class="small text-success mt-1">
                                            <i class="fas fa-check-circle me-1"></i> {{ count($activeCampaign->attachments['images']) }} flyer image(s) attached.
                                            <label class="ms-2 text-danger"><input type="checkbox" name="clear_images" value="1"> Clear existing</label>
                                        </div>
                                    @endif
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small fw-bold mb-1">Image Caption (Optional, supports {name})</label>
                                    <input type="text" name="image_caption" class="form-control form-control-sm" placeholder="e.g. Warm wishes, {first_name}!">
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small fw-bold mb-1">Upload PDF / Brochure (Optional)</label>
                                    <input type="file" name="documents[]" id="festiveDocuments" class="form-control form-control-sm" accept=".pdf,.doc,.docx" multiple>
                                    @if(!empty($activeCampaign?->attachments['documents']))
                                        <div class="small text-success mt-1">
                                            <i class="fas fa-file-pdf me-1"></i> {{ count($activeCampaign->attachments['documents']) }} document(s) attached.
                                            <label class="ms-2 text-danger"><input type="checkbox" name="clear_documents" value="1"> Clear existing</label>
                                        </div>
                                    @endif
                                </div>
                                <div>
                                    <label class="form-label small fw-bold mb-1">Event / RSVP Link URL (Optional)</label>
                                    <input type="text" id="festiveUrlInput" class="form-control form-control-sm"
                                        placeholder="https://pmccuk.org/events"
                                        value="{{ $activeCampaign?->attachments['urls'][0]['url'] ?? '' }}">
                                    <input type="hidden" name="urls" id="festiveUrlsPayload" value='@json($activeCampaign?->attachments["urls"] ?? [])'>
                                </div>
                            </div>
                        </div>

                        <div class="col-12 d-flex justify-content-end gap-2">
                            <button type="submit" id="btnSaveCampaign" class="btn btn-success rounded-pill px-4 fw-bold shadow-sm">
                                <i class="fas fa-save me-1"></i> {{ $activeCampaign ? 'Update Festive Campaign' : 'Create & Load Member Table' }}
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Click-to-Send Member Directory Table -->
    <div class="card border-0 shadow-sm rounded-4">
        <div class="card-header bg-white border-bottom py-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h6 class="mb-0 fw-bold text-dark">
                        <i class="fas fa-mouse-pointer text-success me-2"></i>Click Member Name to Send Individual Festive Invite
                    </h6>
                    <small class="text-muted">Clicking a name personalizes <code>{name}</code> / <code>{first_name}</code> and sends text + all attachments immediately.</small>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2">
                    <div class="form-check form-switch mb-0 me-2">
                        <input class="form-check-input" type="checkbox" id="chkConfirmBeforeClick">
                        <label class="form-check-label small fw-bold" for="chkConfirmBeforeClick">Ask confirm before click</label>
                    </div>

                    <div class="btn-group btn-group-sm" role="group">
                        <button type="button" class="btn btn-dark filter-btn active" data-filter="all" onclick="setStatusFilter('all', this)">All</button>
                        <button type="button" class="btn btn-outline-warning filter-btn" data-filter="pending" onclick="setStatusFilter('pending', this)">Pending</button>
                        <button type="button" class="btn btn-outline-success filter-btn" data-filter="sent" onclick="setStatusFilter('sent', this)">Sent</button>
                        <button type="button" class="btn btn-outline-danger filter-btn" data-filter="failed" onclick="setStatusFilter('failed', this)">Failed</button>
                        <button type="button" class="btn btn-outline-secondary filter-btn" data-filter="revoked" onclick="setStatusFilter('revoked', this)">Revoked</button>
                    </div>

                    <input type="text" id="memberSearchInput" class="form-control form-control-sm" style="width:230px;"
                        placeholder="Search name, PMCC ID, phone..." oninput="filterMemberTable()">
                </div>
            </div>
        </div>

        <div class="card-body p-0">
            @if(!$activeCampaign)
                <div class="p-5 text-center text-muted">
                    <i class="fas fa-hand-point-up fa-2x text-success mb-2"></i>
                    <h6 class="fw-bold text-dark">Save Your Festive Campaign Above First</h6>
                    <p class="small mb-0">Once you click <strong>Create & Load Member Table</strong>, you can send invites one-by-one by clicking each member's name below.</p>
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="festiveMembersTable">
                        <thead class="bg-light text-muted small text-uppercase">
                            <tr>
                                <th class="ps-3" style="width:55px;">#</th>
                                <th style="width:130px;">Member ID</th>
                                <th>Member Name <span class="text-success fw-normal">(Click Name to Send)</span></th>
                                <th>WhatsApp Number</th>
                                <th>Status</th>
                                <th class="text-end pe-3" style="width:260px;">Actions (Send / Preview / Revoke)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($directoryMembers as $idx => $m)
                            @php
                                $st = $m['status'] ?? 'pending';
                                $msgIds = !empty($m['message_ids']) && is_array($m['message_ids']) ? $m['message_ids'] : (!empty($m['message_id']) ? [$m['message_id']] : []);
                                $hasRevocable = ($st === 'sent' && count($msgIds) > 0);
                            @endphp
                            <tr class="festive-row"
                                id="row-{{ $idx }}"
                                data-index="{{ $idx }}"
                                data-status="{{ $st }}"
                                data-search="{{ strtolower(($m['name'] ?? '') . ' ' . ($m['membership_id'] ?? '') . ' ' . ($m['phone'] ?? '') . ' ' . ($m['display_phone'] ?? '')) }}">
                                <td class="ps-3 text-muted small">{{ $idx + 1 }}</td>
                                <td><span class="badge bg-light text-dark border font-monospace">{{ $m['membership_id'] ?? 'PMCC' }}</span></td>
                                <td>
                                    <button type="button"
                                        id="nameBtn-{{ $idx }}"
                                        class="member-click-btn {{ $st === 'sent' ? 'is-sent' : ($st === 'revoked' ? 'is-revoked' : ($st === 'failed' ? 'is-failed' : '')) }}"
                                        onclick="sendToMember({{ $idx }})"
                                        title="Click to send festive invite to {{ $m['name'] }}">
                                        <i class="fab fa-whatsapp"></i>
                                        <span>{{ $m['name'] }}</span>
                                    </button>
                                </td>
                                <td class="font-monospace small">{{ $m['display_phone'] ?: $m['phone'] }}</td>
                                <td id="statusCell-{{ $idx }}">
                                    @if($st === 'sent')
                                        <span class="badge bg-success rounded-pill">✅ Sent</span>
                                        <div class="text-muted" style="font-size:11px;">
                                            {{ $m['sent_at'] ?? '' }} • {{ count($msgIds) }} item(s)
                                        </div>
                                    @elseif($st === 'revoked')
                                        <span class="badge bg-warning text-dark rounded-pill">🚫 Revoked</span>
                                        <div class="text-muted" style="font-size:11px;">{{ $m['revoked_at'] ?? '' }}</div>
                                    @elseif($st === 'failed')
                                        <span class="badge bg-danger rounded-pill">❌ Failed</span>
                                        <div class="text-danger" style="font-size:11px;">{{ Str::limit($m['error'] ?? 'Failed', 45) }}</div>
                                    @else
                                        <span class="badge bg-secondary-subtle text-dark border rounded-pill">⏳ Pending</span>
                                    @endif
                                </td>
                                <td class="text-end pe-3 text-nowrap">
                                    <button type="button" class="btn btn-xs btn-outline-secondary me-1"
                                        onclick="previewMemberMessage({{ $idx }})" title="Preview message">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                    <button type="button" id="sendBtn-{{ $idx }}"
                                        class="btn btn-xs {{ $st === 'sent' ? 'btn-outline-success' : 'btn-success' }} me-1"
                                        onclick="sendToMember({{ $idx }})">
                                        <i class="fas fa-paper-plane me-1"></i>{{ $st === 'sent' ? 'Resend' : 'Send' }}
                                    </button>
                                    <button type="button" id="revokeBtn-{{ $idx }}"
                                        class="btn btn-xs btn-outline-danger {{ $hasRevocable ? '' : 'd-none' }}"
                                        onclick="revokeMemberMessage({{ $idx }})"
                                        title="Revoke message + all attachments for everyone">
                                        <i class="fas fa-undo-alt me-1"></i>Revoke
                                    </button>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>

<!-- Preview Modal -->
<div class="modal fade" id="modalMemberPreview" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content rounded-4 border-0 shadow">
            <div class="modal-header bg-dark text-white">
                <h6 class="modal-title fw-bold"><i class="fab fa-whatsapp text-success me-2"></i>Personalized Message Preview</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="small text-muted mb-2" id="previewRecipientMeta"></div>
                <pre id="previewMessageBody" class="p-3 bg-light rounded-3 border small mb-0" style="white-space:pre-wrap;font-family:inherit;"></pre>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
    const activeCampaignId = @json($activeCampaign?->id);
    const directoryMembers = @json($directoryMembers);
    let currentFilter = 'all';

    function switchCampaign(id) {
        if (!id) {
            window.location.href = "{{ route('admin.whatsapp.festive.index') }}";
        } else {
            window.location.href = "{{ route('admin.whatsapp.festive.index') }}?campaign=" + encodeURIComponent(id);
        }
    }

    function insertFestiveVar(token) {
        const ta = document.getElementById('festiveMessage');
        if (!ta) return;
        const start = ta.selectionStart || 0;
        const end = ta.selectionEnd || 0;
        ta.value = ta.value.substring(0, start) + token + ta.value.substring(end);
        ta.focus();
        ta.selectionStart = ta.selectionEnd = start + token.length;
    }

    function applyFestiveTemplate(tplId) {
        const sel = document.getElementById('festiveTemplateSelect');
        const opt = sel?.options[sel.selectedIndex];
        if (!opt || !tplId) return;

        let body = opt.getAttribute('data-body') || '';
        const footer = opt.getAttribute('data-footer') || '';
        const rawBtns = opt.getAttribute('data-buttons') || '[]';
        let btns = [];
        try { btns = JSON.parse(rawBtns); } catch (e) {}

        if (footer && !body.includes(footer)) {
            body += "\n\n_" + footer + "_";
        }
        if (Array.isArray(btns) && btns.length > 0) {
            const lines = [];
            btns.forEach(b => {
                if (b.type === 'url' && b.value) {
                    lines.push(`👉 *${b.text || 'Link'}*: ${b.value}`);
                    const urlInput = document.getElementById('festiveUrlInput');
                    if (urlInput && !urlInput.value) urlInput.value = b.value;
                } else if (b.type === 'call' && b.value) {
                    lines.push(`📞 *${b.text || 'Call'}*: ${b.value}`);
                }
            });
            if (lines.length) body += "\n\n" + lines.join("\n");
        }
        document.getElementById('festiveMessage').value = body;
    }

    document.getElementById('formFestiveCampaign')?.addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('btnSaveCampaign');
        const urlVal = (document.getElementById('festiveUrlInput')?.value || '').trim();
        document.getElementById('festiveUrlsPayload').value = urlVal ? JSON.stringify([{ url: urlVal, title: 'Event Link' }]) : '[]';

        const fd = new FormData(this);
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';

        fetch("{{ route('admin.whatsapp.festive.save') }}", {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
            body: fd
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.redirect) {
                window.location.href = data.redirect;
            } else {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-save me-1"></i> Save Campaign';
                alert(data.message || 'Failed to save campaign.');
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-save me-1"></i> Save Campaign';
            alert('Network error: ' + err);
        });
    });

    function previewMemberMessage(idx) {
        const m = directoryMembers[idx];
        if (!m) return;
        let msg = document.getElementById('festiveMessage')?.value || '';
        const name = (m.name || 'Community Member').trim();
        const isGeneric = name.toLowerCase() === 'community member';
        const firstName = isGeneric ? 'Community Member' : (name.split(/\s+/)[0] || name);

        msg = msg.replace(/\{name\}/gi, name)
                 .replace(/\{first_name\}/gi, firstName)
                 .replace(/\{membership_id\}/gi, m.membership_id || 'N/A')
                 .replace(/\{phone\}/gi, m.display_phone || m.phone || '')
                 .replace(/\{year\}/gi, String(new Date().getFullYear()));

        document.getElementById('previewRecipientMeta').textContent = `To: ${name} (${m.display_phone || m.phone})`;
        document.getElementById('previewMessageBody').textContent = msg;
        new bootstrap.Modal(document.getElementById('modalMemberPreview')).show();
    }

    function updateSummaryCounters(counts) {
        if (!counts) return;
        document.getElementById('statTotal').textContent = counts.total;
        document.getElementById('statPending').textContent = counts.pending;
        document.getElementById('statSent').textContent = counts.sent;
        document.getElementById('statRevokedFail').textContent = (counts.revoked || 0) + (counts.failed || 0);
        const pct = counts.total > 0 ? Math.round((counts.sent / counts.total) * 100) : 0;
        const bar = document.getElementById('campaignProgressBar');
        if (bar) bar.style.width = pct + '%';
    }

    function sendToMember(idx) {
        if (!activeCampaignId) return;
        const m = directoryMembers[idx];
        if (!m) return;

        const row = document.getElementById('row-' + idx);
        const currentStatus = row?.getAttribute('data-status') || 'pending';
        const askConfirm = document.getElementById('chkConfirmBeforeClick')?.checked;

        if (currentStatus === 'sent') {
            if (!confirm(`Already sent to ${m.name} at ${m.sent_at || 'earlier'}.\n\nSend again?`)) {
                return;
            }
        } else if (askConfirm) {
            if (!confirm(`Send festive WhatsApp invite to ${m.name} (${m.display_phone || m.phone})?`)) {
                return;
            }
        }

        const statusCell = document.getElementById('statusCell-' + idx);
        const nameBtn = document.getElementById('nameBtn-' + idx);
        const sendBtn = document.getElementById('sendBtn-' + idx);
        const revokeBtn = document.getElementById('revokeBtn-' + idx);

        statusCell.innerHTML = '<span class="badge bg-info rounded-pill"><span class="spinner-border spinner-border-sm me-1" style="width:10px;height:10px;"></span> Sending...</span>';
        nameBtn.disabled = true;
        sendBtn.disabled = true;

        fetch(`{{ url('admin/whatsapp/festive-invites') }}/${activeCampaignId}/send-member`, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                index: idx,
                custom_message: document.getElementById('festiveMessage')?.value || ''
            })
        })
        .then(r => r.json())
        .then(data => {
            nameBtn.disabled = false;
            sendBtn.disabled = false;

            if (data.recipient) {
                directoryMembers[idx] = data.recipient;
            }
            if (data.counts) {
                updateSummaryCounters(data.counts);
            }

            if (data.success) {
                const rec = data.recipient || {};
                const itemCount = Array.isArray(rec.message_ids) ? rec.message_ids.length : 1;
                row.setAttribute('data-status', 'sent');
                nameBtn.classList.remove('is-failed', 'is-revoked');
                nameBtn.classList.add('is-sent');
                sendBtn.className = 'btn btn-xs btn-outline-success me-1';
                sendBtn.innerHTML = '<i class="fas fa-paper-plane me-1"></i>Resend';
                statusCell.innerHTML = `<span class="badge bg-success rounded-pill">✅ Sent</span><div class="text-muted" style="font-size:11px;">${rec.sent_at || ''} • ${itemCount} item(s)</div>`;
                if (revokeBtn) revokeBtn.classList.remove('d-none');
            } else {
                const err = data.recipient?.error || data.message || 'Failed';
                row.setAttribute('data-status', 'failed');
                nameBtn.classList.remove('is-sent', 'is-revoked');
                nameBtn.classList.add('is-failed');
                statusCell.innerHTML = `<span class="badge bg-danger rounded-pill">❌ Failed</span><div class="text-danger" style="font-size:11px;">${err}</div>`;
            }
            filterMemberTable();
        })
        .catch(err => {
            nameBtn.disabled = false;
            sendBtn.disabled = false;
            statusCell.innerHTML = '<span class="badge bg-danger rounded-pill">❌ Network Error</span>';
            alert('Network error: ' + err);
        });
    }

    function revokeMemberMessage(idx) {
        if (!activeCampaignId) return;
        const m = directoryMembers[idx];
        if (!m || !confirm(`Revoke (Delete for Everyone) the message AND all attachments sent to ${m.name} on WhatsApp?`)) {
            return;
        }

        const revokeBtn = document.getElementById('revokeBtn-' + idx);
        const statusCell = document.getElementById('statusCell-' + idx);
        const nameBtn = document.getElementById('nameBtn-' + idx);
        const sendBtn = document.getElementById('sendBtn-' + idx);
        const row = document.getElementById('row-' + idx);

        if (revokeBtn) {
            revokeBtn.disabled = true;
            revokeBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        }

        fetch(`{{ url('admin/whatsapp/festive-invites') }}/${activeCampaignId}/revoke-member`, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ index: idx })
        })
        .then(r => r.json())
        .then(data => {
            if (revokeBtn) {
                revokeBtn.disabled = false;
                revokeBtn.innerHTML = '<i class="fas fa-undo-alt me-1"></i>Revoke';
            }
            if (data.success) {
                if (data.recipient) directoryMembers[idx] = data.recipient;
                if (data.counts) updateSummaryCounters(data.counts);
                row.setAttribute('data-status', 'revoked');
                nameBtn.classList.remove('is-sent', 'is-failed');
                nameBtn.classList.add('is-revoked');
                sendBtn.className = 'btn btn-xs btn-success me-1';
                sendBtn.innerHTML = '<i class="fas fa-paper-plane me-1"></i>Send';
                revokeBtn.classList.add('d-none');
                statusCell.innerHTML = `<span class="badge bg-warning text-dark rounded-pill">🚫 Revoked</span><div class="text-muted" style="font-size:11px;">${data.recipient?.revoked_at || ''}</div>`;
                filterMemberTable();
            } else {
                alert(data.message || 'Failed to revoke message.');
            }
        })
        .catch(err => {
            if (revokeBtn) {
                revokeBtn.disabled = false;
                revokeBtn.innerHTML = '<i class="fas fa-undo-alt me-1"></i>Revoke';
            }
            alert('Network error: ' + err);
        });
    }

    function revokeAllCampaignMessages() {
        if (!activeCampaignId) return;
        if (!confirm('⚠️ Are you sure you want to REVOKE ALL sent messages AND all attachments across EVERY member in this campaign on WhatsApp (Delete for Everyone)?')) {
            return;
        }

        const btn = document.getElementById('btnRevokeAllCampaign');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Revoking All...';

        fetch(`{{ url('admin/whatsapp/festive-invites') }}/${activeCampaignId}/revoke-all`, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json'
            }
        })
        .then(r => r.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-undo-alt me-1"></i> Revoke All Sent (Msg + Attachments)';
            if (data.success) {
                alert('✅ ' + data.message);
                window.location.reload();
            } else {
                alert('❌ ' + (data.message || 'Revocation failed.'));
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-undo-alt me-1"></i> Revoke All Sent (Msg + Attachments)';
            alert('Network error: ' + err);
        });
    }

    function deleteCampaign(id) {
        if (!confirm('Delete this festive campaign record? (This only deletes the tracking list, not already sent WhatsApp messages — use Revoke All first if needed.)')) {
            return;
        }
        fetch(`{{ url('admin/whatsapp/festive-invites') }}/${id}`, {
            method: 'DELETE',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                window.location.href = "{{ route('admin.whatsapp.festive.index') }}";
            } else {
                alert(data.message || 'Delete failed.');
            }
        });
    }

    function setStatusFilter(filter, btnEl) {
        currentFilter = filter;
        document.querySelectorAll('.filter-btn').forEach(b => {
            b.classList.remove('btn-dark', 'active');
        });
        btnEl.classList.add('active');
        filterMemberTable();
    }

    function filterMemberTable() {
        const q = (document.getElementById('memberSearchInput')?.value || '').trim().toLowerCase();
        document.querySelectorAll('#festiveMembersTable tbody .festive-row').forEach(row => {
            const st = row.getAttribute('data-status') || 'pending';
            const hay = row.getAttribute('data-search') || '';
            const matchStatus = (currentFilter === 'all' || st === currentFilter);
            const matchText = (!q || hay.includes(q));
            row.style.display = (matchStatus && matchText) ? '' : 'none';
        });
    }
</script>
@endsection
