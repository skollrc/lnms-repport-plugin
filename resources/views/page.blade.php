<div class="container-fluid" style="padding-top: 10px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; margin-bottom:12px;">
        <h3 style="margin:0;">
            <i class="fa fa-line-chart text-primary"></i>
            Infrastructure &amp; SLA Reporter
            <small class="text-muted">v5.1</small>
        </h3>
        <div>
            <span class="label label-primary">{{ count($tasks) }} Task(s)</span>
            <span class="label label-info">{{ count($archives) }} Archived Report(s)</span>
        </div>
    </div>

    @if(!empty($flashSuccess))
        <div class="alert alert-success alert-dismissible" role="alert">
            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
            <i class="fa fa-check-circle"></i> {{ $flashSuccess }}
        </div>
    @endif
    @if(!empty($flashError))
        <div class="alert alert-danger alert-dismissible" role="alert">
            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
            <i class="fa fa-exclamation-triangle"></i> {{ $flashError }}
        </div>
    @endif

    <!-- Navigation Tabs -->
    <ul class="nav nav-tabs" style="margin-bottom: 16px;">
        <li class="{{ $tab === 'tasks' ? 'active' : '' }}">
            <a href="{{ $plugin_url }}?tab=tasks"><i class="fa fa-tasks"></i> Report Tasks</a>
        </li>
        <li class="{{ $tab === 'reports' ? 'active' : '' }}">
            <a href="{{ $plugin_url }}?tab=reports"><i class="fa fa-archive"></i> Report Center ({{ count($archives) }})</a>
        </li>
        <li class="{{ $tab === 'sla' ? 'active' : '' }}">
            <a href="{{ $plugin_url }}?tab=sla"><i class="fa fa-shield"></i> Live SLA</a>
        </li>
        <li class="{{ $tab === 'settings' ? 'active' : '' }}">
            <a href="{{ $plugin_url }}?tab=settings"><i class="fa fa-cogs"></i> Global Settings</a>
        </li>
        <li class="{{ $tab === 'logs' ? 'active' : '' }}">
            <a href="{{ $plugin_url }}?tab=logs"><i class="fa fa-terminal"></i> Logs</a>
        </li>
        @if($currentTask)
            <li class="{{ $tab === 'edit' ? 'active' : '' }}">
                <a href="{{ $plugin_url }}?tab=edit&task_id={{ urlencode($currentTask['id']) }}" style="color:#d97706;font-weight:bold;">
                    <i class="fa fa-pencil"></i> Edit: {{ $currentTask['name'] }}
                </a>
            </li>
        @endif
    </ul>

    <!-- ==================== TAB 1: REPORT TASKS ==================== -->
    @if($tab === 'tasks')
        <div class="panel panel-default">
            <div class="panel-heading"><strong><i class="fa fa-plus-circle"></i> Create New Report Task (from Frequency Template)</strong></div>
            <div class="panel-body">
                <form method="POST" action="{{ $action_url }}" class="form-inline">
                    @csrf
                    <input type="hidden" name="action" value="create_task">
                    <div class="form-group" style="margin-right:8px;">
                        <input type="text" name="new_task_id" class="form-control input-sm" placeholder="Task ID (e.g. weekly-net)" required style="width:170px;">
                    </div>
                    <div class="form-group" style="margin-right:8px;">
                        <input type="text" name="new_task_name" class="form-control input-sm" placeholder="Display Name" required style="width:200px;">
                    </div>
                    <div class="form-group" style="margin-right:8px;">
                        <select name="new_task_template" class="form-control input-sm">
                            <option value="daily">Daily Ops (Exceptions &amp; Alerts)</option>
                            <option value="weekly">Weekly (Network, Sec &amp; Hygiene)</option>
                            <option value="monthly">Monthly (SLA 30d, Capacity &amp; Power)</option>
                            <option value="quarterly">Quarterly Executive (SLA 90d &amp; Trends)</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Create Task</button>
                </form>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong><i class="fa fa-list"></i> Configured Report Tasks</strong></div>
            <div class="table-responsive">
                <table class="table table-striped table-hover" style="margin-bottom:0;">
                    <thead>
                        <tr>
                            <th>Task</th>
                            <th>Profile &amp; Schedule</th>
                            <th>Active Modules &amp; Charts</th>
                            <th>Last Run</th>
                            <th style="width:270px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($tasks as $t)
                            <tr>
                                <td>
                                    <strong>{{ $t['name'] }}</strong><br>
                                    <code style="font-size:11px;">{{ $t['id'] }}</code>
                                    <div class="text-muted" style="font-size:11px;">{{ $t['receiver_email'] ?: 'No recipients' }}</div>
                                </td>
                                <td>
                                    <span class="label label-primary">{{ strtoupper($t['frequency_profile'] ?? 'daily') }}</span>
                                    @if(!empty($t['cron_enabled']))
                                        <span class="label label-success"><i class="fa fa-clock-o"></i> {{ $t['cron_expression'] }}</span>
                                        @if(!empty($t['next_run']))
                                            <div class="text-muted" style="font-size:11px;margin-top:2px;">Next: {{ $t['next_run'] }}</div>
                                        @endif
                                    @else
                                        <span class="label label-default">Schedule Off</span>
                                    @endif
                                </td>
                                <td>
                                    @if(!empty($t['include_device_summary'])) <span class="label label-default">Fleet</span> @endif
                                    @if(!empty($t['include_port_errors'])) <span class="label label-warning">Port Err</span> @endif
                                    @if(!empty($t['include_port_saturation'])) <span class="label label-info">Sat</span> @endif
                                    @if(!empty($t['include_routing'])) <span class="label label-success">Routing ({{ $t['routing_mode'] }})</span> @endif
                                    @if(!empty($t['include_system_health'])) <span class="label label-info">Health/OOB</span> @endif
                                    @if(!empty($t['include_power_ups'])) <span class="label label-warning">Power</span> @endif
                                    @if(!empty($t['include_security_wifi'])) <span class="label label-primary">Wi-Fi/Apps</span> @endif
                                    @if(!empty($t['include_sla'])) <span class="label label-info">SLA {{ $t['sla_window'] }}</span> @endif
<div style="margin-top:4px;font-size:11px;">
<span class="label label-danger">{{ strtoupper($t['report_format'] ?? 'pdf') }}</span>
<span class="badge" style="background:#b91c1c;">{{ count($t['critical_assets'] ?? []) }} VIP</span>
<span class="badge">{{ count($t['ports']) }} Ports</span>
<span class="badge">{{ count($t['pinned_graphs'] ?? []) }} Graphs</span>
</div>
                                </td>
                                <td style="font-size:12px;">
                                    @if(!empty($t['last_run_at']))
                                        <div>{{ $t['last_run_at'] }}</div>
                                        <span class="label {{ ($t['last_run_status'] ?? '') === 'ok' ? 'label-success' : 'label-danger' }}">{{ $t['last_run_status'] }}</span>
                                    @else
                                        <span class="text-muted">Never</span>
                                    @endif
                                </td>
                                <td>
                                    <a href="{{ $plugin_url }}?tab=edit&task_id={{ urlencode($t['id']) }}" class="btn btn-xs btn-primary"><i class="fa fa-pencil"></i> Edit</a>
                                    <a href="{{ $plugin_url }}?action=preview&task_id={{ urlencode($t['id']) }}" target="_blank" class="btn btn-xs btn-default"><i class="fa fa-eye"></i> Preview</a>
<a href="{{ $plugin_url }}?action=download_pdf&task_id={{ urlencode($t['id']) }}" target="_blank" class="btn btn-xs btn-danger" title="Open A4 PDF"><i class="fa fa-file-pdf-o"></i> PDF</a>
                                    <form method="POST" action="{{ $action_url }}" style="display:inline;">
                                        @csrf
                                        <input type="hidden" name="action" value="run_archive_now">
                                        <input type="hidden" name="task_id" value="{{ $t['id'] }}">
                                        <button type="submit" class="btn btn-xs btn-info" title="Generate and store snapshot in Report Center"><i class="fa fa-archive"></i></button>
                                    </form>
                                    <form method="POST" action="{{ $action_url }}" style="display:inline;">
                                        @csrf
                                        <input type="hidden" name="action" value="test_send">
                                        <input type="hidden" name="task_id" value="{{ $t['id'] }}">
                                        <button type="submit" class="btn btn-xs btn-success" title="Send email now"><i class="fa fa-paper-plane"></i></button>
                                    </form>
                                    <form method="POST" action="{{ $action_url }}" style="display:inline;" onsubmit="return confirm('Delete task {{ $t['id'] }}?');">
                                        @csrf
                                        <input type="hidden" name="action" value="delete_task">
                                        <input type="hidden" name="task_id" value="{{ $t['id'] }}">
                                        <button type="submit" class="btn btn-xs btn-danger" title="Delete"><i class="fa fa-trash"></i></button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted" style="padding:20px;">No tasks configured yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- ==================== TAB 2: REPORT CENTER (ARCHIVES) ==================== -->
    @if($tab === 'reports')
        <div class="panel panel-default">
            <div class="panel-body" style="padding:10px 15px;">
                <form method="GET" action="{{ $plugin_url }}" class="form-inline">
                    <input type="hidden" name="tab" value="reports">
                    <label style="margin-right:6px;">Frequency:</label>
                    <select name="archive_freq" class="form-control input-sm" style="margin-right:12px;">
                        @foreach(['all' => 'All Frequencies', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'custom' => 'Custom'] as $fk => $fl)
                            <option value="{{ $fk }}" {{ $archiveFreq === $fk ? 'selected' : '' }}>{{ $fl }}</option>
                        @endforeach
                    </select>
                    <label style="margin-right:6px;">Task:</label>
                    <select name="archive_task" class="form-control input-sm" style="margin-right:12px;">
                        <option value="all">All Tasks</option>
                        @foreach($tasks as $tk)
                            <option value="{{ $tk['id'] }}" {{ $archiveTask === $tk['id'] ? 'selected' : '' }}>{{ $tk['name'] }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-filter"></i> Filter</button>
                </form>
            </div>
        </div>

        <div class="row">
            <div class="col-md-4">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong><i class="fa fa-history"></i> Archived Snapshots ({{ count($archives) }})</strong></div>
                    <div class="list-group" style="max-height:720px; overflow-y:auto;">
                        @forelse($archives as $arch)
                            @php $isSel = $selectedArchive && ($selectedArchive['id'] === $arch['id']); @endphp
                            <a href="{{ $plugin_url }}?tab=reports&archive_freq={{ urlencode($archiveFreq) }}&archive_task={{ urlencode($archiveTask) }}&selected_archive={{ urlencode($arch['id']) }}"
                               class="list-group-item {{ $isSel ? 'active' : '' }}">
                                <div style="display:flex;justify-content:space-between;align-items:center;">
                                    <strong>{{ $arch['task_name'] ?? $arch['task_id'] }}</strong>
                                    <span class="label {{ $isSel ? 'label-default' : 'label-primary' }}">{{ strtoupper($arch['frequency'] ?? 'custom') }}</span>
                                </div>
                                <div style="font-size:11px;margin-top:3px;">
                                    <i class="fa fa-calendar"></i> {{ $arch['created_at'] ?? '' }}
                                    &middot; {{ round(((int) ($arch['size_bytes'] ?? 0)) / 1024, 1) }} KB
                                    &middot; <em>{{ $arch['delivery_status'] ?? 'archived' }}</em>
                                </div>
                                @if(!empty($arch['kpis']))
                                    <div style="font-size:11px;margin-top:3px;opacity:0.9;">
                                        Down: {{ (int) ($arch['kpis']['devices_down'] ?? 0) }} |
                                        Port Err: {{ (int) ($arch['kpis']['port_errors_count'] ?? 0) }} |
                                        BGP Down: {{ (int) ($arch['kpis']['bgp_down'] ?? 0) }}
                                    </div>
                                @endif
                            </a>
                        @empty
                            <div class="list-group-item text-muted text-center" style="padding:25px;">
                                No archived reports yet. Click the <i class="fa fa-archive"></i> button on a task or run a scheduled report.
                            </div>
                        @endforelse
                    </div>
                </div>
            </div>

            <div class="col-md-8">
                @if($selectedArchive)
                    <div class="panel panel-default">
                        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;">
                            <div>
                                <strong>{{ $selectedArchive['subject'] ?? $selectedArchive['id'] }}</strong>
                                <div class="text-muted" style="font-size:11px;">{{ $selectedArchive['created_at'] ?? '' }}</div>
                            </div>
                            <div>
<a href="{{ $plugin_url }}?action=download_archive_pdf&archive_id={{ urlencode($selectedArchive['id']) }}" target="_blank" class="btn btn-xs btn-danger"><i class="fa fa-file-pdf-o"></i> Open PDF</a>
<a href="{{ $plugin_url }}?action=download_archive_pdf&archive_id={{ urlencode($selectedArchive['id']) }}&dl=1" class="btn btn-xs btn-default"><i class="fa fa-download"></i> PDF</a>
<a href="{{ $plugin_url }}?action=view_archive&archive_id={{ urlencode($selectedArchive['id']) }}" target="_blank" class="btn btn-xs btn-info"><i class="fa fa-external-link"></i> Open HTML</a>
                                <form method="POST" action="{{ $action_url }}" style="display:inline;" class="form-inline">
                                    @csrf
                                    <input type="hidden" name="action" value="resend_archive">
                                    <input type="hidden" name="archive_id" value="{{ $selectedArchive['id'] }}">
                                    <input type="text" name="receiver_email" class="form-control input-sm" value="{{ $selectedArchive['recipients'] ?? '' }}" placeholder="Recipient(s)" style="height:22px;font-size:11px;width:165px;">
                                    <button type="submit" class="btn btn-xs btn-success"><i class="fa fa-paper-plane"></i> Resend</button>
                                </form>
                                <form method="POST" action="{{ $action_url }}" style="display:inline;" onsubmit="return confirm('Delete this archived snapshot?');">
                                    @csrf
                                    <input type="hidden" name="action" value="delete_archive">
                                    <input type="hidden" name="archive_id" value="{{ $selectedArchive['id'] }}">
                                    <button type="submit" class="btn btn-xs btn-danger"><i class="fa fa-trash"></i></button>
                                </form>
                            </div>
                        </div>
                        <div class="panel-body" style="padding:0;">
                            <iframe id="archiveViewerFrame"
                                    src="{{ $plugin_url }}?action=view_archive&archive_id={{ urlencode($selectedArchive['id']) }}"
                                    style="width:100%; height:720px; border:0;"></iframe>
                        </div>
                    </div>
                @else
                    <div class="well text-center text-muted" style="padding:60px 20px;">
                        <i class="fa fa-file-text-o fa-3x" style="margin-bottom:10px;"></i>
                        <p>Select an archived report on the left to consult, print/PDF, or resend it.</p>
                    </div>
                @endif
            </div>
        </div>
    @endif

    <!-- ==================== TAB 3: EDIT TASK ==================== -->
    @if($tab === 'edit' && $currentTask)
        <!-- Quick Frequency Templates Bar -->
        <div class="panel panel-info" style="margin-bottom:14px;">
            <div class="panel-body" style="padding:10px 15px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <div>
                    <strong><i class="fa fa-magic"></i> Apply Frequency Template</strong>
                    <small class="text-muted">(preserves recipients, ports &amp; pinned graphs):</small>
                </div>
                <div>
                    @foreach(['daily' => 'Daily Ops', 'weekly' => 'Weekly Net/Sec', 'monthly' => 'Monthly SLA/Cap', 'quarterly' => 'Quarterly Exec'] as $tplKey => $tplLabel)
                        <form method="POST" action="{{ $action_url }}" style="display:inline;" onsubmit="return confirm('Apply {{ $tplLabel }} defaults to this task?');">
                            @csrf
                            <input type="hidden" name="action" value="apply_template">
                            <input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
                            <input type="hidden" name="template" value="{{ $tplKey }}">
                            <button type="submit" class="btn btn-xs {{ ($currentTask['frequency_profile'] ?? '') === $tplKey ? 'btn-primary' : 'btn-default' }}">
                                {{ $tplLabel }}
                            </button>
                        </form>
                    @endforeach
<a href="{{ $plugin_url }}?action=preview&task_id={{ urlencode($currentTask['id']) }}" target="_blank" class="btn btn-xs btn-warning" style="margin-left:8px;"><i class="fa fa-eye"></i> Preview Cockpit</a>
<a href="{{ $plugin_url }}?action=download_pdf&task_id={{ urlencode($currentTask['id']) }}" target="_blank" class="btn btn-xs btn-danger" style="margin-left:4px;"><i class="fa fa-file-pdf-o"></i> Preview A4 PDF</a>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- LEFT COLUMN: Settings, Scope, 7 Categories & Schedule -->
            <div class="col-md-6">
                <form method="POST" action="{{ $action_url }}">
                    @csrf
                    <input type="hidden" name="action" value="save_task_settings">
                    <input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">

                    <div class="panel panel-default">
                        <div class="panel-heading"><strong><i class="fa fa-sliders"></i> General, Layout &amp; Scope Filters</strong></div>
                        <div class="panel-body">
                            <div class="row">
                                <div class="col-sm-7 form-group">
                                    <label>Report Name</label>
                                    <input type="text" name="name" class="form-control input-sm" value="{{ $currentTask['name'] }}" required>
                                </div>
                                <div class="col-sm-5 form-group">
                                    <label>Frequency Tag</label>
                                    <select name="frequency_profile" class="form-control input-sm">
                                        @foreach(['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'custom' => 'Custom'] as $fk => $fl)
                                            <option value="{{ $fk }}" {{ ($currentTask['frequency_profile'] ?? 'daily') === $fk ? 'selected' : '' }}>{{ $fl }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="form-group">
                                <label>Email Subject</label>
                                <input type="text" name="subject" class="form-control input-sm" value="{{ $currentTask['subject'] }}" required>
                            </div>
                            <div class="form-group">
                                <label>Recipients <small class="text-muted">(comma-separated)</small></label>
                                <input type="text" name="receiver_email" class="form-control input-sm" value="{{ $currentTask['receiver_email'] }}" placeholder="ops@example.com, net@example.com">
                            </div>
                            <div class="row">
                                <div class="col-sm-4 form-group">
                                    <label>Graph Window</label>
                                    <select name="from_time" class="form-control input-sm">
                                        @foreach(['-24h' => 'Last 24h', '-48h' => 'Last 48h', '-7d' => 'Last 7d', '-30d' => 'Last 30d', '-90d' => 'Last 90d', '-365d' => 'Last 365d'] as $wt => $wl)
                                            <option value="{{ $wt }}" {{ ($currentTask['from_time'] ?? '-24h') === $wt ? 'selected' : '' }}>{{ $wl }}</option>
                                        @endforeach
                                    </select>
                                    <input type="hidden" name="to_time" value="{{ $currentTask['to_time'] ?? 'now' }}">
                                </div>
                                <div class="col-sm-4 form-group">
                                    <label>Layout</label>
                                    <select name="layout_columns" class="form-control input-sm">
                                        <option value="1" {{ (int) ($currentTask['layout_columns'] ?? 1) === 1 ? 'selected' : '' }}>1 Col (820px)</option>
                                        <option value="2" {{ (int) ($currentTask['layout_columns'] ?? 1) === 2 ? 'selected' : '' }}>2 Cols (1240px)</option>
                                    </select>
                                </div>
                                <div class="col-sm-2 form-group">
                                    <label>W (px)</label>
                                    <input type="number" name="img_width" class="form-control input-sm" value="{{ $currentTask['img_width'] ?? 900 }}" min="300" max="2000">
                                </div>
                                <div class="col-sm-2 form-group">
                                    <label>H (px)</label>
                                    <input type="number" name="img_height" class="form-control input-sm" value="{{ $currentTask['img_height'] ?? 225 }}" min="100" max="1000">
                                </div>
                            </div>

                            <div class="well well-sm" style="margin-bottom:10px;">
                                <div class="row">
                                    <div class="col-sm-5 form-group" style="margin-bottom:4px;">
                                        <label style="font-size:12px;">Exclude Host Regex <small class="text-muted">(e.g. -lab|test)</small></label>
                                        <input type="text" name="exclude_regex" class="form-control input-sm" value="{{ $currentTask['exclude_regex'] ?? '' }}" placeholder="-lab|pa-440">
                                    </div>
                                    <div class="col-sm-3 form-group" style="margin-bottom:4px;">
                                        <label style="font-size:12px;">Stale Down (d)</label>
                                        <input type="number" name="exclude_stale_days" class="form-control input-sm" value="{{ $currentTask['exclude_stale_days'] ?? 30 }}" min="0" max="365">
                                    </div>
                                    <div class="col-sm-4 form-group" style="margin-bottom:4px;">
                                        <label style="font-size:12px;">Strip Domain Suffix</label>
                                        <input type="text" name="strip_domain" class="form-control input-sm" value="{{ $currentTask['strip_domain'] ?? '' }}" placeholder=".example.edu">
                                    </div>
                                </div>
                            </div>

<div class="row" style="margin-bottom:8px;">
<div class="col-sm-7 form-group" style="margin-bottom:4px;">
<label style="font-size:12px;"><i class="fa fa-file-pdf-o text-danger"></i> Report &amp; Email Format</label>
@php $rf = $currentTask['report_format'] ?? 'pdf'; @endphp
<select name="report_format" class="form-control input-sm">
<option value="pdf" {{ $rf === 'pdf' ? 'selected' : '' }}>A4 PDF Attachment + Executive Summary (Recommended)</option>
<option value="pdf_html" {{ $rf === 'pdf_html' ? 'selected' : '' }}>A4 PDF Attachment + Full Inline HTML</option>
<option value="html" {{ $rf === 'html' ? 'selected' : '' }}>Inline HTML Email Only (Legacy)</option>
</select>
</div>
<div class="col-sm-5 form-group" style="margin-bottom:4px;padding-top:20px;">
<label style="font-weight:normal;font-size:12px;">
<input type="checkbox" name="append_date_subject" value="1" {{ !empty($currentTask['append_date_subject']) ? 'checked' : '' }}>
<strong>Date in Subject</strong> <small class="text-muted">(anti-Gmail clip)</small>
</label>
</div>
</div>
<div class="checkbox" style="margin-top:0;">
<label style="margin-right:12px;"><input type="checkbox" name="include_kpi_banner" value="1" {{ !empty($currentTask['include_kpi_banner']) ? 'checked' : '' }}> <strong>KPI Cockpit (&Delta;)</strong></label>
<label style="margin-right:12px;"><input type="checkbox" name="include_critical_assets" value="1" {{ !empty($currentTask['include_critical_assets']) ? 'checked' : '' }}> <strong>Critical Assets Focus</strong></label>
<label><input type="checkbox" name="archive_on_run" value="1" {{ !empty($currentTask['archive_on_run']) ? 'checked' : '' }}> <strong>Auto-archive (HTML + PDF)</strong></label>
</div>
                        </div>
                    </div>

                    <!-- 7 Modular Categories Accordion -->
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong><i class="fa fa-cubes"></i> Modular Report Categories (7 Bricks)</strong></div>
                        <div class="panel-body" style="padding:10px 14px;">

                            <!-- 1. SLA -->
                            <div class="well well-sm" style="margin-bottom:8px;">
                                <label style="margin:0;">
                                    <input type="checkbox" name="include_sla" value="1" {{ !empty($currentTask['include_sla']) ? 'checked' : '' }}>
                                    <strong>1. Availability &amp; SLA Summary</strong>
                                </label>
                                <div class="form-inline" style="margin-top:6px;">
                                    <span style="font-size:12px;">Focus:</span>
                                    <select name="sla_window" class="form-control input-sm" style="height:26px;">
                                        @foreach(['24h','7d','30d','90d','365d'] as $sw)
                                            <option value="{{ $sw }}" {{ ($currentTask['sla_window'] ?? '30d') === $sw ? 'selected' : '' }}>{{ $sw }}</option>
                                        @endforeach
                                    </select>
                                    <span style="font-size:12px;margin-left:10px;">Top Worst:</span>
                                    <input type="number" name="sla_worst_limit" class="form-control input-sm" value="{{ $currentTask['sla_worst_limit'] ?? 15 }}" min="5" max="100" style="width:65px;height:26px;">
                                </div>
                            </div>

                            <!-- 2. Fleet & Reboots -->
                            <div class="well well-sm" style="margin-bottom:8px;">
                                <label style="margin-right:14px;margin-bottom:0;">
                                    <input type="checkbox" name="include_device_summary" value="1" {{ !empty($currentTask['include_device_summary']) ? 'checked' : '' }}>
                                    <strong>2. Fleet Status by Type</strong> (Recent vs Stale Down)
                                </label>
                                <label style="margin-bottom:0;font-weight:normal;">
                                    <input type="checkbox" name="include_reboots_24h" value="1" {{ !empty($currentTask['include_reboots_24h']) ? 'checked' : '' }}>
                                    List Reboots &lt;24h
                                </label>
                            </div>

                            <!-- 3. Interfaces -->
                            <div class="well well-sm" style="margin-bottom:8px;">
                                <div class="form-inline">
                                    <label style="margin-right:8px;">
                                        <input type="checkbox" name="include_port_errors" value="1" {{ !empty($currentTask['include_port_errors']) ? 'checked' : '' }}>
                                        <strong>3a. Active Port Errors</strong>
                                    </label>
                                    <span style="font-size:12px;">Max:</span>
                                    <input type="number" name="port_errors_limit" class="form-control input-sm" value="{{ $currentTask['port_errors_limit'] ?? 15 }}" min="5" max="100" style="width:60px;height:25px;">
                                </div>
                                <div class="form-inline" style="margin-top:6px;">
                                    <label style="margin-right:8px;">
                                        <input type="checkbox" name="include_port_saturation" value="1" {{ !empty($currentTask['include_port_saturation']) ? 'checked' : '' }}>
                                        <strong>3b. High-Utilization Ports</strong>
                                    </label>
                                    <span style="font-size:12px;">&ge;</span>
                                    <input type="number" name="port_sat_threshold" class="form-control input-sm" value="{{ $currentTask['port_sat_threshold'] ?? 70 }}" min="10" max="100" style="width:60px;height:25px;">%
                                    <span style="font-size:12px;margin-left:6px;">Max:</span>
                                    <input type="number" name="port_sat_limit" class="form-control input-sm" value="{{ $currentTask['port_sat_limit'] ?? 15 }}" min="5" max="50" style="width:55px;height:25px;">
                                </div>
                            </div>

                            <!-- 4. Routing -->
                            <div class="well well-sm" style="margin-bottom:8px;">
                                <div class="form-inline">
                                    <label style="margin-right:10px;">
                                        <input type="checkbox" name="include_routing" value="1" {{ !empty($currentTask['include_routing']) ? 'checked' : '' }}>
                                        <strong>4. Routing (BGP / OSPF / OSPFv3 / VRFs)</strong>
                                    </label>
                                    <select name="routing_mode" class="form-control input-sm" style="height:26px;">
                                        <option value="exceptions" {{ ($currentTask['routing_mode'] ?? 'exceptions') === 'exceptions' ? 'selected' : '' }}>Exceptions Only (Green Silence)</option>
                                        <option value="full" {{ ($currentTask['routing_mode'] ?? '') === 'full' ? 'selected' : '' }}>Full Table</option>
                                    </select>
                                </div>
                            </div>

                            <!-- 5. Security, Wi-Fi & Apps -->
                            <div class="well well-sm" style="margin-bottom:8px;">
                                <label style="margin:0;">
                                    <input type="checkbox" name="include_security_wifi" value="1" {{ !empty($currentTask['include_security_wifi']) ? 'checked' : '' }}>
                                    <strong>5. Wireless Controllers &amp; Linux Applications Summary</strong>
                                </label>
                            </div>

                            <!-- 6. System, OOB & Optics -->
                            <div class="well well-sm" style="margin-bottom:8px;">
                                <label style="margin:0;">
                                    <input type="checkbox" name="include_system_health" value="1" {{ !empty($currentTask['include_system_health']) ? 'checked' : '' }}>
                                    <strong>6. Compute, Storage, OOB Hardware (iDRAC/CIMC/SAN) &amp; SFP dBm</strong>
                                </label>
                                <div class="form-inline" style="margin-top:6px;font-size:12px;">
                                    CPU &ge; <input type="number" name="cpu_warn_pct" class="form-control input-sm" value="{{ $currentTask['cpu_warn_pct'] ?? 85 }}" min="50" max="100" style="width:55px;height:25px;">%
                                    RAM &ge; <input type="number" name="mem_warn_pct" class="form-control input-sm" value="{{ $currentTask['mem_warn_pct'] ?? 90 }}" min="50" max="100" style="width:55px;height:25px;">%
                                    Disk &ge; <input type="number" name="disk_warn_pct" class="form-control input-sm" value="{{ $currentTask['disk_warn_pct'] ?? 85 }}" min="50" max="100" style="width:55px;height:25px;">%
                                </div>
                            </div>

                            <!-- 7. Power -->
                            <div class="well well-sm" style="margin-bottom:0;">
                                <div class="form-inline">
                                    <label style="margin-right:10px;">
                                        <input type="checkbox" name="include_power_ups" value="1" {{ !empty($currentTask['include_power_ups']) ? 'checked' : '' }}>
                                        <strong>7. Power, UPS &amp; PDU</strong>
                                    </label>
                                    <select name="power_mode" class="form-control input-sm" style="height:26px;">
                                        <option value="exceptions" {{ ($currentTask['power_mode'] ?? 'exceptions') === 'exceptions' ? 'selected' : '' }}>Alerts Only</option>
                                        <option value="full" {{ ($currentTask['power_mode'] ?? '') === 'full' ? 'selected' : '' }}>Alerts + Top Load/Watts</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Schedule Panel -->
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong><i class="fa fa-clock-o"></i> Automated Schedule (Cron)</strong></div>
                        <div class="panel-body">
                            <div class="checkbox" style="margin-top:0;">
                                <label>
                                    <input type="checkbox" name="cron_enabled" value="1" {{ !empty($currentTask['cron_enabled']) ? 'checked' : '' }}>
                                    <strong>Enable Automated Scheduling</strong>
                                </label>
                            </div>
                            <div class="row">
                                <div class="col-sm-4 form-group">
                                    <label>Preset</label>
                                    <select name="cron_preset" id="cronPresetSelect" class="form-control input-sm">
                                        @foreach(['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'custom' => 'Custom Cron'] as $ck => $cl)
                                            <option value="{{ $ck }}" {{ ($currentTask['cron_preset'] ?? 'daily') === $ck ? 'selected' : '' }}>{{ $cl }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-sm-4 form-group">
                                    <label>Time (HH:MM)</label>
                                    <input type="time" name="cron_time" class="form-control input-sm" value="{{ $currentTask['cron_time'] ?? '08:00' }}">
                                </div>
                                <div class="col-sm-4 form-group">
                                    <label>Day (Wk 0-6 / Mo 1-28)</label>
                                    <input type="number" name="cron_day" class="form-control input-sm" value="{{ $currentTask['cron_day'] ?? '1' }}" min="0" max="28">
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Custom / Effective Cron Expression</label>
                                <input type="text" name="cron_expression" class="form-control input-sm" value="{{ $currentTask['cron_expression'] ?? '0 8 * * *' }}">
                            </div>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block"><i class="fa fa-save"></i> Save All Task Settings</button>
                </form>
            </div>

<!-- RIGHT COLUMN: Critical Assets, Pinned Ports & Pinned Device Graphs -->
<div class="col-md-6">
<div class="panel panel-danger">
<div class="panel-heading">
<strong><i class="fa fa-star"></i> Critical Assets Focus — VIP Devices ({{ count($currentTask['critical_assets'] ?? []) }})</strong>
<span class="pull-right" style="font-size:11px;color:#991b1b;">Auto KPIs &amp; RRD by Role</span>
</div>
<div class="panel-body">
<p class="text-muted" style="font-size:11.5px;margin-top:0;">Highlight Firewalls, Core Switches/Routers, WLCs, SAN Storage, UPS, or Hypervisors right after Page 1 with role-tailored SQL metrics and RRD graphs.</p>
<form method="POST" action="{{ $action_url }}" id="addCriticalAssetForm">
@csrf
<input type="hidden" name="action" value="add_critical_asset_to_task">
<input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
<input type="hidden" name="device_id" id="caDeviceId">
<input type="hidden" name="hostname" id="caDeviceHost">
<div class="form-group" style="position:relative;margin-bottom:8px;">
<label style="font-size:12px;">1. Search Critical Device</label>
<input type="text" id="caSearchInput" class="form-control input-sm" placeholder="Type hostname, sysName, OS (e.g. fw-irl, core, wlc, sc5020, ups)..." autocomplete="off">
<div id="caSearchResults" class="list-group" style="position:absolute;z-index:1000;width:100%;max-height:220px;overflow-y:auto;display:none;box-shadow:0 4px 10px rgba(0,0,0,0.15);"></div>
</div>
<div class="row">
<div class="col-sm-5 form-group" style="margin-bottom:8px;">
<label style="font-size:12px;">2. Asset Profile</label>
<select name="role" class="form-control input-sm">
<option value="auto">Auto-Detect (by Type / OS)</option>
<option value="firewall">Firewall / Security</option>
<option value="network">Core Switch / Router</option>
<option value="wireless">Wireless Controller</option>
<option value="storage">Storage SAN / NAS</option>
<option value="power">UPS / PDU Power</option>
<option value="server">Server / Hypervisor</option>
</select>
</div>
<div class="col-sm-4 form-group" style="margin-bottom:8px;">
<label style="font-size:12px;">3. Label <small class="text-muted">(opt.)</small></label>
<input type="text" name="label" class="form-control input-sm" placeholder="e.g. Core FW Irlande">
</div>
<div class="col-sm-3 form-group" style="margin-bottom:8px;">
<label style="font-size:12px;">4. Max RRD</label>
<select name="max_graphs" class="form-control input-sm">
<option value="2" selected>2 Graphs</option>
<option value="1">1 Graph</option>
<option value="3">3 Graphs</option>
<option value="4">4 Graphs</option>
</select>
</div>
</div>
<div class="form-group" style="margin-bottom:8px;">
<label style="font-size:11.5px;">Graph Override <small class="text-muted">(empty = smart auto-selection, or click detected tags)</small></label>
<input type="text" name="graphs" id="caGraphsInput" class="form-control input-sm" placeholder="Auto (or comma-separated graph names)">
<div id="caDetectedGraphs" style="margin-top:4px;font-size:11px;"></div>
</div>
<button type="submit" class="btn btn-danger btn-xs"><i class="fa fa-plus"></i> Add Critical Asset</button>
</form>
<hr style="margin:10px 0;">
<table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:0;">
<thead><tr><th>VIP Device</th><th>Role</th><th>Graphs</th><th style="text-align:right;width:105px;">Actions</th></tr></thead>
<tbody>
@forelse(($currentTask['critical_assets'] ?? []) as $caIdx => $caItem)
<tr>
<td>
<strong>{{ ($caItem['label'] ?? '') !== '' ? $caItem['label'] : $caItem['hostname'] }}</strong>
@if(!empty($caItem['label']))<div class="text-muted" style="font-size:10.5px;">{{ $caItem['hostname'] }}</div>@endif
</td>
<td><span class="label label-default">{{ strtoupper($caItem['role'] ?? 'auto') }}</span></td>
<td style="font-size:11px;">
@if(!empty($caItem['graphs']))<code>{{ implode(', ', $caItem['graphs']) }}</code>
@else<span class="text-success">Auto (max {{ (int) ($caItem['max_graphs'] ?? 2) }})</span>@endif
</td>
<td style="text-align:right;white-space:nowrap;">
<form method="POST" action="{{ $action_url }}" style="display:inline;">@csrf
<input type="hidden" name="action" value="move_critical_asset_in_task"><input type="hidden" name="task_id" value="{{ $currentTask['id'] }}"><input type="hidden" name="asset_index" value="{{ $caIdx }}"><input type="hidden" name="direction" value="up">
<button type="submit" class="btn btn-xs btn-default"><i class="fa fa-arrow-up"></i></button>
</form>
<form method="POST" action="{{ $action_url }}" style="display:inline;">@csrf
<input type="hidden" name="action" value="move_critical_asset_in_task"><input type="hidden" name="task_id" value="{{ $currentTask['id'] }}"><input type="hidden" name="asset_index" value="{{ $caIdx }}"><input type="hidden" name="direction" value="down">
<button type="submit" class="btn btn-xs btn-default"><i class="fa fa-arrow-down"></i></button>
</form>
<form method="POST" action="{{ $action_url }}" style="display:inline;">@csrf
<input type="hidden" name="action" value="delete_critical_asset_from_task"><input type="hidden" name="task_id" value="{{ $currentTask['id'] }}"><input type="hidden" name="asset_index" value="{{ $caIdx }}">
<button type="submit" class="btn btn-xs btn-danger"><i class="fa fa-trash"></i></button>
</form>
</td>
</tr>
@empty
<tr><td colspan="4" class="text-muted">No critical assets selected yet.</td></tr>
@endforelse
</tbody>
</table>
</div>
</div>
<!-- Pinned Interfaces -->
                <div class="panel panel-primary">
                    <div class="panel-heading"><strong><i class="fa fa-plug"></i> Pinned Port Graphs ({{ count($currentTask['ports']) }})</strong></div>
                    <div class="panel-body">
                        <form method="POST" action="{{ $action_url }}" id="addPortForm">
                            @csrf
                            <input type="hidden" name="action" value="add_port_to_task">
                            <input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
                            <input type="hidden" name="port_id" id="selectedPortId">

                            <div class="form-group" style="position:relative;">
                                <label>1. Search Device / Port</label>
                                <input type="text" id="portSearchInput" class="form-control input-sm" placeholder="Hostname, ifName, ifAlias..." autocomplete="off">
                                <div id="portSearchResults" class="list-group" style="position:absolute;z-index:1000;width:100%;max-height:220px;overflow-y:auto;display:none;box-shadow:0 4px 10px rgba(0,0,0,0.15);"></div>
                            </div>
                            <div class="row">
                                <div class="col-sm-5 form-group">
                                    <input type="text" name="desc1" id="portDesc1" class="form-control input-sm" placeholder="Circuit / Site Label" required>
                                </div>
                                <div class="col-sm-3 form-group">
                                    <input type="text" name="desc2" id="portDesc2" class="form-control input-sm" placeholder="Capacity / Note">
                                </div>
                                <div class="col-sm-4 form-group">
                                    <select name="graph_type" class="form-control input-sm">
                                        <option value="port_bits">Traffic (port_bits)</option>
                                        <option value="port_errors">Errors (port_errors)</option>
                                        <option value="port_upkts">Unicast Pkts</option>
                                        <option value="port_nupkts">Non-Unicast Pkts</option>
                                    </select>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary btn-xs"><i class="fa fa-plus"></i> Add Port Graph</button>
                        </form>

                        <hr style="margin:12px 0;">
                        <table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:0;">
                            <thead><tr><th>Port</th><th>Label &amp; Type</th><th style="width:95px;">Actions</th></tr></thead>
                            <tbody>
                                @forelse($currentTask['ports'] as $idx => $p)
                                    <tr>
                                        <td><code>#{{ $p['id'] }}</code></td>
                                        <td>
                                            <strong>{{ $p['desc1'] ?? '' }}</strong>
                                            @if(!empty($p['desc2'])) <span class="text-muted">({{ $p['desc2'] }})</span> @endif
                                            <br><span class="label label-default">{{ $p['graph_type'] ?? 'port_bits' }}</span>
                                        </td>
                                        <td>
                                            <form method="POST" action="{{ $action_url }}" style="display:inline;">
                                                @csrf
                                                <input type="hidden" name="action" value="move_port_in_task">
                                                <input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
                                                <input type="hidden" name="port_index" value="{{ $idx }}">
                                                <input type="hidden" name="direction" value="up">
                                                <button type="submit" class="btn btn-xs btn-default" title="Up">&uarr;</button>
                                            </form>
                                            <form method="POST" action="{{ $action_url }}" style="display:inline;">
                                                @csrf
                                                <input type="hidden" name="action" value="delete_port_from_task">
                                                <input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
                                                <input type="hidden" name="port_index" value="{{ $idx }}">
                                                <button type="submit" class="btn btn-xs btn-danger" title="Remove"><i class="fa fa-times"></i></button>
                                            </form>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="3" class="text-muted text-center">No port graphs pinned.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Pinned Device Graphs (Dynamic discovery from MariaDB) -->
                <div class="panel panel-info">
                    <div class="panel-heading"><strong><i class="fa fa-area-chart"></i> Pinned Device Graphs ({{ count($currentTask['pinned_graphs'] ?? []) }})</strong></div>
                    <div class="panel-body">
                        <form method="POST" action="{{ $action_url }}" id="addDeviceGraphForm">
                            @csrf
                            <input type="hidden" name="action" value="add_graph_to_task">
                            <input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
                            <input type="hidden" name="device_id" id="selectedDeviceId">
                            <input type="hidden" name="hostname" id="selectedDeviceHost">

                            <div class="form-group" style="position:relative;">
                                <label>1. Search Device <small class="text-muted">(Firewall, WLC, UPS, Server, Switch...)</small></label>
                                <input type="text" id="deviceSearchInput" class="form-control input-sm" placeholder="Hostname, type, or OS (e.g. panos, ciscowlc, ups)..." autocomplete="off">
                                <div id="deviceSearchResults" class="list-group" style="position:absolute;z-index:1000;width:100%;max-height:220px;overflow-y:auto;display:none;box-shadow:0 4px 10px rgba(0,0,0,0.15);"></div>
                            </div>
                            <div class="row">
                                <div class="col-sm-6 form-group">
                                    <label>2. Available Graph on Device</label>
                                    <select name="graph" id="deviceGraphSelect" class="form-control input-sm" required>
                                        <option value="">-- Select a device first --</option>
                                    </select>
                                </div>
                                <div class="col-sm-6 form-group">
                                    <label>3. Custom Chart Title</label>
                                    <input type="text" name="label" id="deviceGraphLabel" class="form-control input-sm" placeholder="Auto-filled">
                                </div>
                            </div>
                            <button type="submit" class="btn btn-info btn-xs"><i class="fa fa-plus"></i> Pin Device Graph</button>
                        </form>

                        <hr style="margin:12px 0;">
                        <table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:0;">
                            <thead><tr><th>Device &amp; Title</th><th>Graph Key</th><th style="width:95px;">Actions</th></tr></thead>
                            <tbody>
                                @forelse(($currentTask['pinned_graphs'] ?? []) as $gIdx => $pg)
                                    <tr>
                                        <td><strong>{{ $pg['label'] ?? $pg['hostname'] }}</strong></td>
                                        <td><code>{{ $pg['graph'] ?? '' }}</code></td>
                                        <td>
                                            <form method="POST" action="{{ $action_url }}" style="display:inline;">
                                                @csrf
                                                <input type="hidden" name="action" value="move_graph_in_task">
                                                <input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
                                                <input type="hidden" name="graph_index" value="{{ $gIdx }}">
                                                <input type="hidden" name="direction" value="up">
                                                <button type="submit" class="btn btn-xs btn-default">&uarr;</button>
                                            </form>
                                            <form method="POST" action="{{ $action_url }}" style="display:inline;">
                                                @csrf
                                                <input type="hidden" name="action" value="delete_graph_from_task">
                                                <input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
                                                <input type="hidden" name="graph_index" value="{{ $gIdx }}">
                                                <button type="submit" class="btn btn-xs btn-danger"><i class="fa fa-times"></i></button>
                                            </form>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="3" class="text-muted text-center">No device graphs pinned yet (e.g. panos_sessions, wireless_clients, load).</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <!-- ==================== TAB 4: LIVE SLA ==================== -->
    @if($tab === 'sla')
        <div class="panel panel-default">
            <div class="panel-heading"><strong><i class="fa fa-filter"></i> Live SLA Scope Filters</strong></div>
            <div class="panel-body" style="padding:10px 15px;">
                <form method="GET" action="{{ $plugin_url }}" class="form-inline">
                    <input type="hidden" name="tab" value="sla">
                    <select name="sla_type" class="form-control input-sm" style="margin-right:6px;">
                        <option value="">All Device Types</option>
                        @foreach(($sla['available_types'] ?? []) as $dt)
                            <option value="{{ $dt }}" {{ ($slaFilters['type'] ?? '') === $dt ? 'selected' : '' }}>{{ $dt }}</option>
                        @endforeach
                    </select>
                    <select name="sla_os" class="form-control input-sm" style="margin-right:6px;">
                        <option value="">All OSes</option>
                        @foreach(($sla['available_oses'] ?? []) as $os)
                            <option value="{{ $os }}" {{ ($slaFilters['os'] ?? '') === $os ? 'selected' : '' }}>{{ $os }}</option>
                        @endforeach
                    </select>
                    <input type="text" name="sla_exclude_regex" class="form-control input-sm" value="{{ $slaFilters['exclude_regex'] ?? '' }}" placeholder="Exclude regex (e.g. -lab)" style="width:180px;margin-right:6px;">
                    <input type="number" name="sla_exclude_stale_days" class="form-control input-sm" value="{{ (int) ($slaFilters['exclude_stale_days'] ?? 0) }}" min="0" max="365" title="Exclude stale down devices (> N days)" style="width:90px;margin-right:4px;">
                    <span class="text-muted" style="font-size:12px;margin-right:10px;">stale days</span>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-refresh"></i> Apply</button>
                </form>
            </div>
        </div>

        @if($sla)
            <div class="row" style="margin-bottom:14px;">
                <div class="col-sm-2">
                    <div class="well well-sm text-center" style="margin-bottom:0;">
                        <div class="text-muted" style="font-size:11px;">MONITORED FLEET</div>
                        <div style="font-size:20px;font-weight:bold;">{{ (int) $sla['device_count'] }}</div>
                        <div style="font-size:11px;">
                            <span class="text-success">{{ (int) $sla['up_count'] }} Up</span> /
                            <span class="text-danger">{{ (int) $sla['down_count'] }} Down</span>
                        </div>
                        @if(!empty($sla['excluded_count']) || !empty($sla['stale_down_count']))
                            <div class="text-muted" style="font-size:10px;">
                                Excl: {{ (int) ($sla['excluded_count'] ?? 0) }} regex, {{ (int) ($sla['stale_down_count'] ?? 0) }} stale
                            </div>
                        @endif
                    </div>
                </div>
                @foreach(['24h' => 'Last 24h', '7d' => 'Last 7d', '30d' => 'Last 30d', '90d' => 'Last 90d', '365d' => 'Last 365d'] as $wk => $wl)
                    @php
                        $val = $sla['global'][$wk] ?? null;
                        $lbl = $val === null ? 'label-default' : ($val >= 99.9 ? 'label-success' : ($val >= 99.0 ? 'label-warning' : 'label-danger'));
                    @endphp
                    <div class="col-sm-2">
                        <div class="well well-sm text-center" style="margin-bottom:0;">
                            <div class="text-muted" style="font-size:11px;">{{ strtoupper($wl) }}</div>
                            <div style="margin-top:6px;">
                                <span class="label {{ $lbl }}" style="font-size:14px;">{{ $val !== null ? number_format($val, 3) . '%' : 'N/A' }}</span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="row">
                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong>Availability by Device Type</strong></div>
                        <div class="table-responsive">
                            <table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:0;">
                                <thead><tr><th>Type</th><th>Devices</th><th class="text-right">30d</th><th class="text-right">90d</th><th class="text-right">365d</th></tr></thead>
                                <tbody>
                                    @foreach($sla['by_type'] as $r)
                                        <tr>
                                            <td><strong>{{ $r['type'] }}</strong></td>
                                            <td>{{ (int) $r['total'] }} ({{ (int) $r['up'] }} up)</td>
                                            <td class="text-right">{{ $r['pct']['30d'] !== null ? number_format($r['pct']['30d'], 3).'%' : 'N/A' }}</td>
                                            <td class="text-right"><strong>{{ $r['pct']['90d'] !== null ? number_format($r['pct']['90d'], 3).'%' : 'N/A' }}</strong></td>
                                            <td class="text-right">{{ $r['pct']['365d'] !== null ? number_format($r['pct']['365d'], 3).'%' : 'N/A' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong>Availability by OS</strong></div>
                        <div class="table-responsive">
                            <table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:0;">
                                <thead><tr><th>OS</th><th>Devices</th><th class="text-right">30d</th><th class="text-right">90d</th><th class="text-right">365d</th></tr></thead>
                                <tbody>
                                    @foreach($sla['by_os'] as $r)
                                        <tr>
                                            <td><strong>{{ $r['os'] }}</strong></td>
                                            <td>{{ (int) $r['total'] }} ({{ (int) $r['up'] }} up)</td>
                                            <td class="text-right">{{ $r['pct']['30d'] !== null ? number_format($r['pct']['30d'], 3).'%' : 'N/A' }}</td>
                                            <td class="text-right"><strong>{{ $r['pct']['90d'] !== null ? number_format($r['pct']['90d'], 3).'%' : 'N/A' }}</strong></td>
                                            <td class="text-right">{{ $r['pct']['365d'] !== null ? number_format($r['pct']['365d'], 3).'%' : 'N/A' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel panel-default">
                <div class="panel-heading"><strong>Per-Device Availability (Lowest 90d First &mdash; Top 100)</strong></div>
                <div class="table-responsive">
                    <table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:0;">
                        <thead>
                            <tr><th>Device</th><th>Type / OS</th><th>Status</th><th class="text-right">24h</th><th class="text-right">7d</th><th class="text-right">30d</th><th class="text-right">90d</th><th class="text-right">365d</th><th class="text-right">90d Outage</th></tr>
                        </thead>
                        <tbody>
                            @foreach(array_slice($sla['devices'], 0, 100) as $d)
                                <tr>
                                    <td><a href="{{ url('device/device=' . $d['device_id'] . '/') }}"><strong>{{ $d['hostname'] }}</strong></a></td>
                                    <td>{{ $d['type'] }} / {{ $d['os'] }}</td>
                                    <td><span class="label {{ $d['status'] ? 'label-success' : 'label-danger' }}">{{ $d['status'] ? 'UP' : 'DOWN' }}</span></td>
                                    @foreach(['24h','7d','30d','90d','365d'] as $w)
                                        <td class="text-right">{{ $d['pct'][$w] !== null ? number_format($d['pct'][$w], 3).'%' : 'N/A' }}</td>
                                    @endforeach
                                    <td class="text-right">{{ number_format((float) $d['downtime_90d_min'], 1) }} min</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    @endif

    <!-- ==================== TAB 5: GLOBAL SETTINGS ==================== -->
    @if($tab === 'settings')
        <form method="POST" action="{{ $action_url }}">
            @csrf
            <input type="hidden" name="action" value="save_global_config">
            <div class="row">
                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong><i class="fa fa-key"></i> LibreNMS API Connection</strong></div>
                        <div class="panel-body">
                            <div class="form-group">
                                <label>LibreNMS Internal Base URL</label>
                                <input type="text" name="librenms_url" class="form-control input-sm" value="{{ $config['librenms_url'] }}" required>
                                <p class="help-block" style="font-size:11px;">Used by the plugin to fetch RRD graph PNGs (e.g. http://127.0.0.1 or https://nms.domain.tld).</p>
                            </div>
                            <div class="form-group">
                                <label>LibreNMS API Token <small class="text-muted">(leave blank to keep current)</small></label>
                                <input type="password" name="api_token" class="form-control input-sm" placeholder="{{ !empty($config['api_token']) ? '******** (configured)' : 'Paste API token' }}" autocomplete="new-password">
                            </div>
                            <div class="checkbox">
                                <label>
                                    <input type="checkbox" name="verify_tls" value="1" {{ !empty($config['verify_tls']) ? 'checked' : '' }}>
                                    Verify SSL/TLS certificate when calling LibreNMS API
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong><i class="fa fa-envelope"></i> Mail Delivery Mode</strong></div>
                        <div class="panel-body">
                            <div class="form-group">
                                <label>Transport Mode</label>
                                <select name="mail_mode" id="mailModeSelect" class="form-control input-sm">
                                    <option value="librenms" {{ ($config['mail_mode'] ?? 'librenms') === 'librenms' ? 'selected' : '' }}>Use LibreNMS Global Mail Settings (Recommended)</option>
                                    <option value="local" {{ ($config['mail_mode'] ?? '') === 'local' ? 'selected' : '' }}>Localhost Relay (127.0.0.1:25 or sendmail)</option>
                                    <option value="custom" {{ ($config['mail_mode'] ?? '') === 'custom' ? 'selected' : '' }}>Custom External SMTP</option>
                                </select>
                            </div>

                            <div class="alert alert-info" style="font-size:12px;padding:8px 12px;">
                                <strong>Detected LibreNMS Mail Config:</strong>
                                backend=<code>{{ $librenmsMail['transport'] ?: 'mail' }}</code>,
                                from=<code>{{ $librenmsMail['from'] ?: 'not set' }}</code>
                                @if(!empty($librenmsMail['smtp_host']))
                                    , host=<code>{{ $librenmsMail['smtp_host'] }}:{{ $librenmsMail['smtp_port'] ?: 25 }}</code>
                                @endif
                            </div>

                            <div class="row">
                                <div class="col-sm-6 form-group">
                                    <label>Fallback From Email</label>
                                    <input type="email" name="from_email" class="form-control input-sm" value="{{ $config['from_email'] }}">
                                </div>
                                <div class="col-sm-6 form-group">
                                    <label>Fallback From Name</label>
                                    <input type="text" name="from_name" class="form-control input-sm" value="{{ $config['from_name'] }}">
                                </div>
                            </div>

                            <div id="localMailBox" style="display:none;">
                                <div class="row">
                                    <div class="col-sm-5 form-group">
                                        <label>Local Transport</label>
                                        <select name="local_transport" class="form-control input-sm">
                                            <option value="smtp" {{ ($config['local_transport'] ?? 'smtp') === 'smtp' ? 'selected' : '' }}>SMTP 127.0.0.1:25</option>
                                            <option value="sendmail" {{ ($config['local_transport'] ?? '') === 'sendmail' ? 'selected' : '' }}>Sendmail binary</option>
                                        </select>
                                    </div>
                                    <div class="col-sm-7 form-group">
                                        <label>Sendmail Path</label>
                                        <input type="text" name="sendmail_path" class="form-control input-sm" value="{{ $config['sendmail_path'] }}">
                                    </div>
                                </div>
                            </div>

                            <div id="customSmtpBox" style="display:none;">
                                <div class="row">
                                    <div class="col-sm-6 form-group">
                                        <label>SMTP Server</label>
                                        <input type="text" name="smtp_server" class="form-control input-sm" value="{{ $config['smtp_server'] }}">
                                    </div>
                                    <div class="col-sm-3 form-group">
                                        <label>Port</label>
                                        <input type="number" name="smtp_port" class="form-control input-sm" value="{{ $config['smtp_port'] }}">
                                    </div>
                                    <div class="col-sm-3 form-group">
                                        <label>Encryption</label>
                                        <select name="smtp_encryption" class="form-control input-sm">
                                            @foreach(['none' => 'None', 'tls' => 'STARTTLS', 'ssl' => 'SSL'] as $ek => $el)
                                                <option value="{{ $ek }}" {{ ($config['smtp_encryption'] ?? 'none') === $ek ? 'selected' : '' }}>{{ $el }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                <div class="checkbox" style="margin-top:0;">
                                    <label><input type="checkbox" name="smtp_auth" value="1" {{ !empty($config['smtp_auth']) ? 'checked' : '' }}> Use SMTP Authentication</label>
                                </div>
                                <div class="row">
                                    <div class="col-sm-6 form-group">
                                        <label>Username</label>
                                        <input type="text" name="smtp_username" class="form-control input-sm" value="{{ $config['smtp_username'] }}">
                                    </div>
                                    <div class="col-sm-6 form-group">
                                        <label>Password <small class="text-muted">(blank to keep)</small></label>
                                        <input type="password" name="smtp_password" class="form-control input-sm" autocomplete="new-password">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save Global Settings</button>
        </form>
    @endif

    <!-- ==================== TAB 6: LOGS & CRON ==================== -->
    @if($tab === 'logs')
        <div class="panel panel-default">
            <div class="panel-heading"><strong><i class="fa fa-clock-o"></i> System Cron Entry</strong></div>
            <div class="panel-body">
                <p style="font-size:12px;">Add this line to <code>/etc/cron.d/librenms-lnms-repport-plugin</code> to run all scheduled tasks automatically:</p>
                <pre style="margin-bottom:0;">* * * * * librenms /opt/librenms/lnms lnms-repport-plugin:run >> /opt/librenms/storage/app/lnms-repport-plugin/cron.log 2>&1</pre>
            </div>
        </div>
        <div class="panel panel-default">
            <div class="panel-heading"><strong><i class="fa fa-terminal"></i> Execution Logs (Last 120 Lines)</strong></div>
            <div class="panel-body" style="padding:0;">
                <pre style="margin:0;border:0;max-height:520px;overflow:auto;font-size:12px;background:#0f172a;color:#e2e8f0;padding:14px;">{{ $logs }}</pre>
            </div>
        </div>
    @endif
</div>

<script>
(function () {
    var pluginUrl = @json($plugin_url);

    // Mail mode toggle in Global Settings
    var mailSel = document.getElementById('mailModeSelect');
    if (mailSel) {
        var toggleMail = function () {
            var v = mailSel.value;
            var lb = document.getElementById('localMailBox');
            var cb = document.getElementById('customSmtpBox');
            if (lb) lb.style.display = (v === 'local') ? 'block' : 'none';
            if (cb) cb.style.display = (v === 'custom') ? 'block' : 'none';
        };
        mailSel.addEventListener('change', toggleMail);
        toggleMail();
    }

    // Port search AJAX
    var portInput = document.getElementById('portSearchInput');
    var portRes   = document.getElementById('portSearchResults');
    var portTimer = null;
    if (portInput && portRes) {
        portInput.addEventListener('input', function () {
            clearTimeout(portTimer);
            var q = portInput.value.trim();
            if (q.length < 2) { portRes.style.display = 'none'; return; }
            portTimer = setTimeout(function () {
                fetch(pluginUrl + '?action=search_ports&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (items) {
                        portRes.innerHTML = '';
                        if (!Array.isArray(items) || !items.length) { portRes.style.display = 'none'; return; }
                        items.forEach(function (it) {
                            var a = document.createElement('a');
                            a.href = '#';
                            a.className = 'list-group-item';
                            a.style.padding = '6px 10px';
                            a.style.fontSize = '12px';
                            a.textContent = it.label;
                            a.onclick = function (e) {
                                e.preventDefault();
                                document.getElementById('selectedPortId').value = it.port_id;
                                document.getElementById('portDesc1').value = it.host + ' - ' + it.ifName;
                                document.getElementById('portDesc2').value = it.ifAlias || '';
                                portInput.value = it.label;
                                portRes.style.display = 'none';
                            };
                            portRes.appendChild(a);
                        });
                        portRes.style.display = 'block';
                    }).catch(function () { portRes.style.display = 'none'; });
            }, 250);
        });
    }

    // Device search + dynamic device graph discovery AJAX
    var devInput  = document.getElementById('deviceSearchInput');
    var devRes    = document.getElementById('deviceSearchResults');
    var caInput = document.getElementById('caSearchInput'), caRes = document.getElementById('caSearchResults'), caGraphs = document.getElementById('caGraphsInput'), caTags = document.getElementById('caDetectedGraphs'), caTimer = null;
    if (caInput && caRes) {
        caInput.addEventListener('input', function () {
            clearTimeout(caTimer);
            var q = caInput.value.trim();
            if (q.length < 2) { caRes.style.display = 'none'; return; }
            caTimer = setTimeout(function () {
                fetch(pluginUrl + '?action=search_devices&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (items) {
                        caRes.innerHTML = '';
                        if (!Array.isArray(items) || !items.length) { caRes.style.display = 'none'; return; }
                        items.forEach(function (it) {
                            var a = document.createElement('a');
                            a.href = '#'; a.className = 'list-group-item'; a.style.cssText = 'padding:6px 10px;font-size:12px;';
                            a.textContent = it.label;
                            a.onclick = function (e) {
                                e.preventDefault();
                                document.getElementById('caDeviceId').value = it.device_id;
                                document.getElementById('caDeviceHost').value = it.hostname;
                                caInput.value = it.label; caRes.style.display = 'none';
                                if (caTags) {
                                    caTags.innerHTML = '<span class="text-muted">Detecting RRD graphs...</span>';
                                    fetch(pluginUrl + '?action=device_graphs&device_id=' + encodeURIComponent(it.device_id), { credentials: 'same-origin' })
                                        .then(function (r) { return r.json(); })
                                        .then(function (graphs) {
                                            caTags.innerHTML = '';
                                            if (!Array.isArray(graphs)) return;
                                            graphs.forEach(function (g) {
                                                var sp = document.createElement('span');
                                                sp.className = 'label label-info'; sp.style.cssText = 'margin:0 4px 3px 0;cursor:pointer;display:inline-block;';
                                                sp.textContent = '+ ' + g;
                                                sp.onclick = function () {
                                                    if (!caGraphs) return;
                                                    var cur = caGraphs.value.trim(), parts = cur ? cur.split(/[\s,;]+/) : [];
                                                    if (parts.indexOf(g) === -1) { parts.push(g); caGraphs.value = parts.join(', '); }
                                                };
                                                caTags.appendChild(sp);
                                            });
                                        });
                                }
                            };
                            caRes.appendChild(a);
                        });
                        caRes.style.display = 'block';
                    });
            }, 250);
        });
    }

    var graphSel  = document.getElementById('deviceGraphSelect');
    var graphLbl  = document.getElementById('deviceGraphLabel');
    var devTimer  = null;
    if (devInput && devRes && graphSel) {
        devInput.addEventListener('input', function () {
            clearTimeout(devTimer);
            var q = devInput.value.trim();
            if (q.length < 2) { devRes.style.display = 'none'; return; }
            devTimer = setTimeout(function () {
                fetch(pluginUrl + '?action=search_devices&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (items) {
                        devRes.innerHTML = '';
                        if (!Array.isArray(items) || !items.length) { devRes.style.display = 'none'; return; }
                        items.forEach(function (it) {
                            var a = document.createElement('a');
                            a.href = '#';
                            a.className = 'list-group-item';
                            a.style.padding = '6px 10px';
                            a.style.fontSize = '12px';
                            a.textContent = it.label;
                            a.onclick = function (e) {
                                e.preventDefault();
                                document.getElementById('selectedDeviceId').value = it.device_id;
                                document.getElementById('selectedDeviceHost').value = it.hostname;
                                devInput.value = it.label;
                                devRes.style.display = 'none';
                                graphSel.innerHTML = '<option value="">Loading available graphs...</option>';
                                fetch(pluginUrl + '?action=device_graphs&device_id=' + encodeURIComponent(it.device_id), { credentials: 'same-origin' })
                                    .then(function (r) { return r.json(); })
                                    .then(function (graphs) {
                                        graphSel.innerHTML = '';
                                        if (!Array.isArray(graphs) || !graphs.length) {
                                            graphSel.innerHTML = '<option value="">No graphs detected</option>';
                                            return;
                                        }
                                        graphs.forEach(function (g) {
                                            var opt = document.createElement('option');
                                            opt.value = g;
                                            opt.textContent = g;
                                            graphSel.appendChild(opt);
                                        });
                                        if (graphLbl) {
                                            graphLbl.value = it.hostname + ' - ' + graphs[0];
                                        }
                                    });
                            };
                            devRes.appendChild(a);
                        });
                        devRes.style.display = 'block';
                    }).catch(function () { devRes.style.display = 'none'; });
            }, 250);
        });

        graphSel.addEventListener('change', function () {
            var host = (document.getElementById('selectedDeviceHost') || {}).value || '';
            if (graphLbl && host && graphSel.value) {
                graphLbl.value = host + ' - ' + graphSel.value;
            }
        });
    }
})();
</script>
