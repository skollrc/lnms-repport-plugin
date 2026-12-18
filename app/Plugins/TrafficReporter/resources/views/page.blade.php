@php
    $flashMessage = session('tr_message');
    $flashError = session('tr_error');
    $mailMode = $globalConfig['mail_mode'] ?? 'librenms';
    $fmtPct = function ($val) {
        return $val === null ? 'N/A' : number_format((float)$val, 3) . '%';
    };
    $pctBadge = function ($val) {
        if ($val === null) return 'label-default';
        if ($val >= 99.9) return 'label-success';
        if ($val >= 99.0) return 'label-warning';
        return 'label-danger';
    };
@endphp
<div class="container-fluid" style="margin-top: 20px;">
    @if($flashMessage)
        <div class="alert alert-success alert-dismissible">
            <button type="button" class="close" data-dismiss="alert">&times;</button>
            <strong><i class="fa fa-check"></i> Success:</strong> {{ $flashMessage }}
        </div>
    @endif
    @if($flashError)
        <div class="alert alert-danger alert-dismissible">
            <button type="button" class="close" data-dismiss="alert">&times;</button>
            <strong><i class="fa fa-exclamation-triangle"></i> Error:</strong> {{ $flashError }}
        </div>
    @endif

    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <h2 style="margin: 0; color: #2c3e50;">
            <i class="fa fa-line-chart text-primary"></i> TrafficReporter &amp; SLA Analytics <small>v3.0 (Composer Native)</small>
        </h2>
    </div>

    <ul class="nav nav-tabs" style="border-bottom: 2px solid #ddd; margin-bottom: 20px;">
        <li class="{{ $activeTab === 'reports' ? 'active' : '' }}">
            <a href="#tab_reports" data-toggle="tab" style="font-weight: bold;"><i class="fa fa-tasks fa-fw"></i> Report Tasks</a>
        </li>
        <li class="{{ $activeTab === 'sla' ? 'active' : '' }}">
            <a href="#tab_sla" data-toggle="tab" style="font-weight: bold;"><i class="fa fa-shield fa-fw"></i> SLA &amp; Availability (IT / Type / OS)</a>
        </li>
        <li class="{{ $activeTab === 'global_settings' ? 'active' : '' }}">
            <a href="#tab_global_settings" data-toggle="tab" style="font-weight: bold;"><i class="fa fa-cogs fa-fw"></i> Global API &amp; Mail Settings</a>
        </li>
        <li class="{{ $activeTab === 'logs' ? 'active' : '' }}">
            <a href="#tab_logs" data-toggle="tab" style="font-weight: bold;"><i class="fa fa-terminal fa-fw"></i> Logs &amp; Diagnostics</a>
        </li>
        @if($currentTask)
        <li class="{{ $activeTab === 'task_detail' ? 'active' : '' }}">
            <a href="#tab_task_detail" data-toggle="tab" style="font-weight: bold; color: #d35400;"><i class="fa fa-pencil-square-o fa-fw"></i> Edit Task: {{ $currentTask['name'] }}</a>
        </li>
        @endif
    </ul>

    <div class="tab-content">
        <!-- ======================= TAB 1: REPORT TASKS ======================= -->
        <div class="tab-pane {{ $activeTab === 'reports' ? 'active' : '' }}" id="tab_reports">
            <div class="panel panel-default">
                <div class="panel-heading" style="background-color: #3c8dbc; color: #fff; padding: 10px 15px; display: flex; justify-content: space-between; align-items: center;">
                    <h3 class="panel-title" style="margin: 0;"><i class="fa fa-list"></i> Configured Traffic &amp; SLA Report Tasks</h3>
                    <button type="button" class="btn btn-success btn-sm" data-toggle="modal" data-target="#modalAddTask"><i class="fa fa-plus"></i> New Report Task</button>
                </div>
                <div class="panel-body">
                    <div class="table-responsive">
                        <table class="table table-hover table-bordered table-striped">
                            <thead>
                                <tr>
                                    <th>Task ID</th>
                                    <th>Report Name</th>
                                    <th>Recipients</th>
                                    <th>Schedule (Laravel Scheduler)</th>
                                    <th>Content</th>
                                    <th>Last Run</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($tasks as $task)
                                <tr>
                                    <td style="vertical-align: middle;"><strong>{{ $task['id'] }}</strong></td>
                                    <td style="vertical-align: middle;">{{ $task['name'] }}</td>
                                    <td style="vertical-align: middle;">{{ $task['receiver_email'] ?: 'Not set' }}</td>
                                    <td style="vertical-align: middle;">
                                        @if(!empty($task['cron_enabled']))
                                            <span class="label label-success"><i class="fa fa-clock-o"></i> {{ $task['cron_expression'] }}</span>
                                            @if(!empty($task['next_run']))
                                                <div class="text-muted" style="font-size: 11px; margin-top: 3px;">Next: {{ $task['next_run'] }}</div>
                                            @endif
                                        @else
                                            <span class="label label-default"><i class="fa fa-pause"></i> Disabled</span>
                                        @endif
                                    </td>
                                    <td style="vertical-align: middle;">
                                        <span class="badge bg-blue">{{ count($task['ports']) }} Ports</span>
                                        @if(!empty($task['include_sla']))
                                            <span class="label label-info">+ SLA ({{ $task['sla_window'] }})</span>
                                        @endif
                                        @if($task['include_device_summary'] ?? true)
                                            <span class="label label-primary">+ Devices</span>
                                        @endif
                                        @if($task['include_port_errors'] ?? true)
                                            <span class="label label-warning">+ Port Errors</span>
                                        @endif
                                        @if($task['include_routing'] ?? true)
                                            <span class="label label-success">+ Routing</span>
                                        @endif
                                    </td>
                                    <td style="vertical-align: middle; font-size: 12px;">
                                        @if(!empty($task['last_run_at']))
                                            <div>{{ $task['last_run_at'] }}</div>
                                            <span class="label {{ ($task['last_run_status'] ?? '') === 'ok' ? 'label-success' : 'label-danger' }}">{{ $task['last_run_status'] }}</span>
                                        @else
                                            <span class="text-muted">Never</span>
                                        @endif
                                    </td>
                                    <td style="vertical-align: middle; white-space: nowrap;">
                                        <a href="{{ url('plugin/TrafficReporter') . '?tab=task_detail&task_id=' . urlencode($task['id']) }}" class="btn btn-xs btn-primary"><i class="fa fa-edit"></i> Edit</a>
                                        <a href="{{ url('plugin/TrafficReporter') . '?action=preview&task_id=' . urlencode($task['id']) }}" target="_blank" rel="noopener" class="btn btn-xs btn-info"><i class="fa fa-eye"></i> Preview</a>
                                        <button type="button" class="btn btn-xs btn-default" onclick="openCopyModal(@json($task['id']), @json($task['name']))"><i class="fa fa-copy"></i> Clone</button>
                                        <button type="button" class="btn btn-xs btn-warning" onclick="runTestSend(@json(url('plugin/TrafficReporter') . '?action=test_send&task_id=' . urlencode($task['id'])), @json($task['id']))"><i class="fa fa-paper-plane"></i> Test Send</button>
                                        <form action="{{ url('plugin/TrafficReporter') }}" method="GET" style="display:inline;" onsubmit="return confirm('Permanently delete task [{{ $task['id'] }}]?');">
<input type="hidden" name="action" value="delete_task">
<input type="hidden" name="task_id" value="{{ $task['id'] }}">
<button type="submit" class="btn btn-xs btn-danger"><i class="fa fa-trash"></i> Delete</button>
                                        </form>
                                    </td>
                                </tr>
                                @empty
                                <tr><td colspan="7" class="text-center text-muted" style="padding: 30px;">No report tasks configured yet. Click <b>New Report Task</b> to create one.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ======================= TAB 2: SLA & AVAILABILITY ======================= -->
        <div class="tab-pane {{ $activeTab === 'sla' ? 'active' : '' }}" id="tab_sla">
            <div class="panel panel-default">
                <div class="panel-heading" style="background-color: #2c3e50; color: #fff; display:flex; justify-content:space-between; align-items:center;">
                    <h3 class="panel-title" style="margin:0;"><i class="fa fa-shield"></i> Global IT System Availability &amp; Breakdown ({{ $slaSummary['device_count'] }} Active Devices)</h3>
                    <form action="{{ url('plugin/TrafficReporter') }}" method="GET" class="form-inline" style="margin:0;">
                        <input type="hidden" name="tab" value="sla">
                        <select name="sla_type" class="form-control input-sm" style="margin-right:5px;">
                            <option value="">All Device Types</option>
                            @foreach($slaSummary['available_types'] as $t)
                                <option value="{{ $t }}" {{ ($slaFilters['type'] ?? '') === $t ? 'selected' : '' }}>Type: {{ $t }}</option>
                            @endforeach
                        </select>
                        <select name="sla_os" class="form-control input-sm" style="margin-right:5px;">
                            <option value="">All OSes</option>
                            @foreach($slaSummary['available_oses'] as $o)
                                <option value="{{ $o }}" {{ ($slaFilters['os'] ?? '') === $o ? 'selected' : '' }}>OS: {{ $o }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-sm btn-info"><i class="fa fa-filter"></i> Filter</button>
                        @if(($slaFilters['type'] ?? '') !== '' || ($slaFilters['os'] ?? '') !== '')
                            <a href="{{ url('plugin/TrafficReporter') . '?tab=sla' }}" class="btn btn-sm btn-default">Reset</a>
                        @endif
                    </form>
                </div>
                <div class="panel-body">
                    <!-- KPI Cards: Global IT Availability -->
                    <div class="row text-center" style="margin-bottom: 20px;">
                        <div class="col-sm-2">
                            <div class="well well-sm" style="margin-bottom:0;">
                                <div class="text-muted" style="font-size:12px;">Monitored Fleet</div>
                                <div style="font-size:20px; font-weight:bold;">{{ $slaSummary['device_count'] }}</div>
                                <div style="font-size:11px;"><span class="text-success">{{ $slaSummary['up_count'] }} Up</span> / <span class="text-danger">{{ $slaSummary['down_count'] }} Down</span></div>
                            </div>
                        </div>
                        @foreach(['24h' => 'Last 24 Hours', '7d' => 'Last 7 Days', '30d' => 'Last 30 Days', '90d' => 'Last 90 Days (Exact)', '365d' => 'Last 365 Days'] as $wKey => $wLabel)
                        <div class="col-sm-2">
                            <div class="well well-sm" style="margin-bottom:0;">
                                <div class="text-muted" style="font-size:12px;">{{ $wLabel }}</div>
                                <div style="font-size:20px; font-weight:bold; margin-top:4px;">
                                    <span class="label {{ $pctBadge($slaSummary['global'][$wKey]) }}" style="font-size:15px;">{{ $fmtPct($slaSummary['global'][$wKey]) }}</span>
                                </div>
                            </div>
                        </div>
                        @endforeach
                    </div>

                    <!-- Breakdown by Device Type and by OS -->
                    <div class="row">
                        <div class="col-md-6">
                            <h4><i class="fa fa-cubes text-primary"></i> Availability by Device Type</h4>
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped table-condensed">
                                    <thead>
                                        <tr>
                                            <th>Device Type</th>
                                            <th class="text-center">Devices</th>
                                            <th class="text-center">30 Days</th>
                                            <th class="text-center">90 Days</th>
                                            <th class="text-center">365 Days</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($slaSummary['by_type'] as $row)
                                        <tr>
                                            <td><strong>{{ $row['type'] }}</strong></td>
                                            <td class="text-center">{{ $row['count'] }} <small class="text-muted">({{ $row['up_count'] }} up)</small></td>
                                            <td class="text-center">{{ $fmtPct($row['availability']['30d']) }}</td>
                                            <td class="text-center"><span class="label {{ $pctBadge($row['availability']['90d']) }}">{{ $fmtPct($row['availability']['90d']) }}</span></td>
                                            <td class="text-center">{{ $fmtPct($row['availability']['365d']) }}</td>
                                        </tr>
                                        @empty
                                        <tr><td colspan="5" class="text-center text-muted">No active devices found.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <h4><i class="fa fa-microchip text-success"></i> Availability by Operating System (OS)</h4>
                            <div class="table-responsive" style="max-height: 320px; overflow-y: auto;">
                                <table class="table table-bordered table-striped table-condensed">
                                    <thead>
                                        <tr>
                                            <th>OS</th>
                                            <th class="text-center">Devices</th>
                                            <th class="text-center">30 Days</th>
                                            <th class="text-center">90 Days</th>
                                            <th class="text-center">365 Days</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse($slaSummary['by_os'] as $row)
                                        <tr>
                                            <td><strong>{{ $row['os'] }}</strong></td>
                                            <td class="text-center">{{ $row['count'] }} <small class="text-muted">({{ $row['up_count'] }} up)</small></td>
                                            <td class="text-center">{{ $fmtPct($row['availability']['30d']) }}</td>
                                            <td class="text-center"><span class="label {{ $pctBadge($row['availability']['90d']) }}">{{ $fmtPct($row['availability']['90d']) }}</span></td>
                                            <td class="text-center">{{ $fmtPct($row['availability']['365d']) }}</td>
                                        </tr>
                                        @empty
                                        <tr><td colspan="5" class="text-center text-muted">No active devices found.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <hr>
                    <h4><i class="fa fa-server text-warning"></i> Per-Device Availability (Sorted by Lowest 90-Day SLA First)</h4>
                    <div class="table-responsive" style="max-height: 500px; overflow-y: auto;">
                        <table class="table table-hover table-bordered table-striped table-condensed">
                            <thead>
                                <tr>
                                    <th>Device</th>
                                    <th>sysName</th>
                                    <th>Type</th>
                                    <th>OS</th>
                                    <th class="text-center">Status</th>
                                    <th class="text-center">24h</th>
                                    <th class="text-center">7d</th>
                                    <th class="text-center">30d</th>
                                    <th class="text-center">90d</th>
                                    <th class="text-center">365d</th>
                                    <th class="text-right">90d Outage</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($slaSummary['devices'] as $dev)
                                <tr>
                                    <td><a href="{{ url('device/' . $dev['device_id']) }}"><strong>{{ $dev['hostname'] }}</strong></a></td>
                                    <td>{{ $dev['sysName'] }}</td>
                                    <td><code>{{ $dev['type'] }}</code></td>
                                    <td><code>{{ $dev['os'] }}</code></td>
                                    <td class="text-center">
                                        <span class="label {{ $dev['status'] === 'up' ? 'label-success' : 'label-danger' }}">{{ strtoupper($dev['status']) }}</span>
                                    </td>
                                    <td class="text-center">{{ $fmtPct($dev['availability']['24h']) }}</td>
                                    <td class="text-center">{{ $fmtPct($dev['availability']['7d']) }}</td>
                                    <td class="text-center">{{ $fmtPct($dev['availability']['30d']) }}</td>
                                    <td class="text-center"><span class="label {{ $pctBadge($dev['availability']['90d']) }}">{{ $fmtPct($dev['availability']['90d']) }}</span></td>
                                    <td class="text-center">{{ $fmtPct($dev['availability']['365d']) }}</td>
                                    <td class="text-right">{{ $dev['downtime_90d_min'] }} min</td>
                                </tr>
                                @empty
                                <tr><td colspan="11" class="text-center text-muted">No matching devices.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ======================= TAB 3: GLOBAL SETTINGS ======================= -->
        <div class="tab-pane {{ $activeTab === 'global_settings' ? 'active' : '' }}" id="tab_global_settings">
            <div class="panel panel-success">
                <div class="panel-heading" style="background-color: #00a65a; color: #fff;"><h3 class="panel-title"><i class="fa fa-cogs"></i> Global LibreNMS API &amp; Mail Delivery Configuration</h3></div>
                <div class="panel-body">
                    <form action="{{ url('plugin/TrafficReporter') }}" method="GET">
<input type="hidden" name="action" value="save_global_config">
<div class="row">
                            <div class="col-md-5">
                                <h4>1. LibreNMS Graph API</h4>
                                <div class="form-group">
                                    <label>LibreNMS Base URL</label>
                                    <input type="url" class="form-control" name="librenms_url" value="{{ $globalConfig['librenms_url'] ?? url('/') }}" required>
                                    <small class="help-block">Local URL reachable by PHP on this server (e.g. <code>http://127.0.0.1</code>).</small>
                                </div>
                                <div class="form-group">
                                    <label>API Token @if(!empty($globalConfig['has_api_token'])) <span class="label label-success">Encrypted &amp; Saved</span> @else <span class="label label-danger">Missing</span> @endif</label>
                                    <input type="password" class="form-control" name="api_token" value="" autocomplete="new-password" placeholder="{{ !empty($globalConfig['has_api_token']) ? '•••••••• (leave blank to keep current token)' : 'Paste LibreNMS API token...' }}">
                                    <small class="help-block">Create one under <i>Settings &rarr; API &rarr; API Settings</i>. Stored encrypted with Laravel AES-256.</small>
                                </div>
                                <div class="checkbox">
                                    <label>
                                        <input type="checkbox" name="verify_tls" value="1" {{ !empty($globalConfig['verify_tls']) ? 'checked' : '' }}>
                                        Verify HTTPS TLS certificates on API requests
                                    </label>
                                </div>
                            </div>

                            <div class="col-md-7">
                                <h4>2. Email Delivery Transport</h4>
                                <div class="form-group">
                                    <label>Mail Transport Mode</label>
                                    <select class="form-control" name="mail_mode" id="gs_mail_mode">
                                        <option value="librenms" {{ $mailMode === 'librenms' ? 'selected' : '' }}>Use LibreNMS Declared Mail Settings (Default / Zero-Config)</option>
                                        <option value="local" {{ $mailMode === 'local' ? 'selected' : '' }}>Local MTA / Postfix / Sendmail (127.0.0.1:25 or sendmail binary)</option>
                                        <option value="custom" {{ $mailMode === 'custom' ? 'selected' : '' }}>Custom SMTP Server</option>
                                    </select>
                                </div>

                                <div id="mailBlockLibrenms" class="well well-sm" style="{{ $mailMode === 'librenms' ? '' : 'display:none;' }} background:#f8fafc; border-left:4px solid #00a65a;">
                                    <strong><i class="fa fa-link"></i> Active LibreNMS Mail Settings Detected:</strong>
                                    <table class="table table-condensed" style="margin: 8px 0 0 0; background: transparent;">
                                        <tr><td style="width:35%;">Backend (<code>email_backend</code>)</td><td><code>{{ $librenmsMailSummary['backend'] }}</code></td></tr>
                                        <tr><td>From (<code>email_from</code>)</td><td><code>{{ $librenmsMailSummary['from_email'] }}</code> ({{ $librenmsMailSummary['from_name'] }})</td></tr>
                                        @if($librenmsMailSummary['backend'] === 'smtp')
                                        <tr><td>SMTP Host</td><td><code>{{ $librenmsMailSummary['smtp_host'] }}:{{ $librenmsMailSummary['smtp_port'] }}</code> (Security: <code>{{ $librenmsMailSummary['smtp_secure'] ?: 'none' }}</code>)</td></tr>
                                        <tr><td>SMTP Auth</td><td>{{ $librenmsMailSummary['smtp_auth'] ? 'Enabled (' . $librenmsMailSummary['smtp_username'] . ')' : 'Disabled' }}</td></tr>
                                        @elseif($librenmsMailSummary['backend'] === 'sendmail')
                                        <tr><td>Sendmail Binary</td><td><code>{{ $librenmsMailSummary['sendmail_path'] }}</code></td></tr>
                                        @endif
                                    </table>
                                </div>

                                <div id="mailBlockLocal" style="{{ $mailMode === 'local' ? '' : 'display:none;' }}">
                                    <div class="row">
                                        <div class="col-sm-6">
                                            <div class="form-group">
                                                <label>Local Delivery Mechanism</label>
                                                <select class="form-control" name="local_transport">
                                                    <option value="smtp" {{ ($globalConfig['local_transport'] ?? 'smtp') === 'smtp' ? 'selected' : '' }}>Local SMTP Relay (127.0.0.1:25, no auth)</option>
                                                    <option value="sendmail" {{ ($globalConfig['local_transport'] ?? '') === 'sendmail' ? 'selected' : '' }}>Local Sendmail Binary</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-sm-6">
                                            <div class="form-group">
                                                <label>Sendmail Binary Path</label>
                                                <input type="text" class="form-control" name="sendmail_path" value="{{ $globalConfig['sendmail_path'] ?? '/usr/sbin/sendmail' }}">
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div id="mailBlockCustom" style="{{ $mailMode === 'custom' ? '' : 'display:none;' }}">
                                    <div class="row">
                                        <div class="col-sm-6">
                                            <div class="form-group">
                                                <label>SMTP Host</label>
                                                <input type="text" class="form-control" name="smtp_server" value="{{ $globalConfig['smtp_server'] ?? '127.0.0.1' }}">
                                            </div>
                                        </div>
                                        <div class="col-sm-3">
                                            <div class="form-group">
                                                <label>SMTP Port</label>
                                                <input type="number" class="form-control" name="smtp_port" value="{{ $globalConfig['smtp_port'] ?? 25 }}" min="1" max="65535">
                                            </div>
                                        </div>
                                        <div class="col-sm-3">
                                            <div class="form-group">
                                                <label>Encryption</label>
                                                <select class="form-control" name="smtp_encryption">
                                                    <option value="none" {{ ($globalConfig['smtp_encryption'] ?? 'none') === 'none' ? 'selected' : '' }}>None</option>
                                                    <option value="tls" {{ ($globalConfig['smtp_encryption'] ?? '') === 'tls' ? 'selected' : '' }}>STARTTLS</option>
                                                    <option value="ssl" {{ ($globalConfig['smtp_encryption'] ?? '') === 'ssl' ? 'selected' : '' }}>SSL / TLS</option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="checkbox">
                                        <label>
                                            <input type="checkbox" name="smtp_auth" id="gs_smtp_auth" value="1" {{ !empty($globalConfig['smtp_auth']) ? 'checked' : '' }}>
                                            Enable SMTP Authentication
                                        </label>
                                    </div>
                                    <div class="row" id="smtpAuthRow" style="{{ !empty($globalConfig['smtp_auth']) ? '' : 'display:none;' }}">
                                        <div class="col-sm-6">
                                            <div class="form-group">
                                                <label>SMTP Username</label>
                                                <input type="text" class="form-control" name="smtp_username" value="{{ $globalConfig['smtp_username'] ?? '' }}">
                                            </div>
                                        </div>
                                        <div class="col-sm-6">
                                            <div class="form-group">
                                                <label>SMTP Password @if(!empty($globalConfig['has_smtp_password'])) <span class="label label-success">Saved</span> @endif</label>
                                                <input type="password" class="form-control" name="smtp_password" value="" autocomplete="new-password" placeholder="{{ !empty($globalConfig['has_smtp_password']) ? '•••••••• (leave blank to keep)' : '' }}">
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div id="senderOverrideBlock" style="{{ $mailMode === 'librenms' ? 'display:none;' : '' }}">
                                    <div class="row">
                                        <div class="col-sm-6">
                                            <div class="form-group">
                                                <label>Sender Email (From)</label>
                                                <input type="email" class="form-control" name="from_email" value="{{ $globalConfig['from_email'] ?? 'librenms@localhost' }}">
                                            </div>
                                        </div>
                                        <div class="col-sm-6">
                                            <div class="form-group">
                                                <label>Sender Display Name</label>
                                                <input type="text" class="form-control" name="from_name" value="{{ $globalConfig['from_name'] ?? 'LibreNMS Traffic Reporter' }}">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <hr>
                        <button type="submit" class="btn btn-success"><i class="fa fa-save"></i> Save Global Settings</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- ======================= TAB 4: LOGS & DIAGNOSTICS ======================= -->
        <div class="tab-pane {{ $activeTab === 'logs' ? 'active' : '' }}" id="tab_logs">
            <div class="panel panel-default" style="border-left: 4px solid #3c8dbc;">
                <div class="panel-heading" style="background:#f5f5f5; font-weight:bold;"><i class="fa fa-stethoscope text-primary"></i> Composer Plugin Runtime Diagnostics</div>
                <div class="panel-body">
                    <table class="table table-condensed" style="margin-bottom:0;">
                        <tr><td style="width:30%;">Web Runtime User</td><td><code>{{ $diagnostics['current_user'] }}</code></td></tr>
                        <tr><td>Persistent Storage Path</td><td><code>{{ $diagnostics['storage_dir'] }}</code></td></tr>
                        <tr>
                            <td>Storage Writable</td>
                            <td>
                                @if($diagnostics['storage_writable'])
                                    <span class="label label-success"><i class="fa fa-check"></i> Writable</span>
                                @else
                                    <span class="label label-danger"><i class="fa fa-times"></i> Not Writable</span>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td>PHPMailer &amp; Cron Expression Libraries</td>
                            <td>
                                <span class="label {{ $diagnostics['phpmailer_loaded'] ? 'label-success' : 'label-danger' }}">PHPMailer</span>
                                <span class="label {{ $diagnostics['cron_lib_loaded'] ? 'label-success' : 'label-danger' }}">dragonmantank/cron-expression</span>
                            </td>
                        </tr>
                        <tr><td>CLI Manual Execution Command</td><td><code>php /opt/librenms/artisan traffic-reporter:run --task=&lt;id&gt; --force</code></td></tr>
                    </table>
                </div>
            </div>

            <div class="panel panel-default">
                <div class="panel-heading" style="background-color: #333; color: #fff; display: flex; justify-content: space-between; align-items: center;">
                    <h3 class="panel-title"><i class="fa fa-terminal"></i> Execution Log (<code>storage/app/traffic-reporter/run.log</code>)</h3>
                    <a href="{{ url('plugin/TrafficReporter') . '?tab=logs' }}" style="color: #00ff00; font-size: 12px;"><i class="fa fa-refresh"></i> Refresh</a>
                </div>
                <div class="panel-body" style="background-color: #000; padding: 0;">
                    <pre style="background-color: #000; color: #00ff00; border: none; padding: 20px; font-family: monospace; white-space: pre-wrap; font-size: 13px; margin: 0; min-height: 320px;">{{ $logs }}</pre>
                </div>
            </div>
        </div>

        <!-- ======================= TAB 5: EDIT TASK ======================= -->
        @if($currentTask)
        <div class="tab-pane {{ $activeTab === 'task_detail' ? 'active' : '' }}" id="tab_task_detail">
            <div class="row">
                <div class="col-md-5">
                    <div class="panel panel-warning">
                        <div class="panel-heading"><h3 class="panel-title"><i class="fa fa-sliders"></i> Report Properties, SLA Section &amp; Schedule</h3></div>
                        <div class="panel-body">
                            <form action="{{ url('plugin/TrafficReporter') }}" method="GET">
<input type="hidden" name="action" value="save_task_settings">
<input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
<div class="form-group">
                                    <label>Task ID</label>
                                    <input type="text" class="form-control" value="{{ $currentTask['id'] }}" disabled>
                                </div>
                                <div class="form-group">
                                    <label>Report Name</label>
                                    <input type="text" class="form-control" name="task_name" value="{{ $currentTask['name'] }}" required>
                                </div>
                                <div class="form-group">
                                    <label>Email Subject</label>
                                    <input type="text" class="form-control" name="subject" value="{{ $currentTask['subject'] }}" required>
                                </div>
                                <div class="form-group">
                                    <label>Recipients (comma-separated emails)</label>
                                    <input type="text" class="form-control" name="receiver_email" value="{{ $currentTask['receiver_email'] }}" placeholder="netops@example.com, noc@example.com">
                                </div>
                                <div class="row">
                                    <div class="col-xs-6">
                                        <div class="form-group">
                                            <label>Graph Time Range</label>
                                            <select class="form-control" name="from_time">
                                                <option value="-24h" {{ ($currentTask['from_time'] ?? '') === '-24h' ? 'selected' : '' }}>Last 24 Hours</option>
                                                <option value="-168h" {{ ($currentTask['from_time'] ?? '') === '-168h' ? 'selected' : '' }}>Last 7 Days</option>
                                                <option value="-720h" {{ ($currentTask['from_time'] ?? '') === '-720h' ? 'selected' : '' }}>Last 30 Days</option>
                                                <option value="-2160h" {{ ($currentTask['from_time'] ?? '') === '-2160h' ? 'selected' : '' }}>Last 90 Days</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-xs-6">
                                        <div class="form-group">
                                            <label>Email Layout</label>
                                            <select class="form-control" name="layout_columns">
                                                <option value="1" {{ ((int) ($currentTask['layout_columns'] ?? 1)) === 1 ? 'selected' : '' }}>1 Column (720px Outlook Safe)</option>
                                                <option value="2" {{ ((int) ($currentTask['layout_columns'] ?? 1)) === 2 ? 'selected' : '' }}>2 Columns (1240px Wide)</option>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-xs-6">
                                        <div class="form-group">
                                            <label>Graph Render Width (px)</label>
                                            <input type="number" class="form-control" name="img_width" value="{{ $currentTask['img_width'] ?? 900 }}" min="300" max="2000">
                                        </div>
                                    </div>
                                    <div class="col-xs-6">
                                        <div class="form-group">
                                            <label>Graph Render Height (px)</label>
                                            <input type="number" class="form-control" name="img_height" value="{{ $currentTask['img_height'] ?? 225 }}" min="100" max="1000">
                                        </div>
                                    </div>
                                </div>

                                <!-- Infrastructure, Port Errors & Routing Blocks -->
                                <div style="background-color: #f4f6f9; border: 1px solid #d2d6de; padding: 14px; border-radius: 4px; margin-bottom: 15px;">
                                    <div style="font-weight: bold; color: #333; margin-bottom: 8px;">
                                        <i class="fa fa-sitemap"></i> Infrastructure &amp; Network Health Blocks
                                    </div>
                                    <div class="checkbox" style="margin-top: 4px;">
                                        <label>
                                            <input type="checkbox" name="include_device_summary" value="1" {{ ($currentTask['include_device_summary'] ?? true) ? 'checked' : '' }}>
                                            <strong>Device Summary by Type</strong> (Up / Warn / Down + Down hosts list)
                                        </label>
                                    </div>
                                    <div class="checkbox" style="margin-top: 4px;">
                                        <label>
                                            <input type="checkbox" name="include_port_errors" value="1" {{ ($currentTask['include_port_errors'] ?? true) ? 'checked' : '' }}>
                                            <strong>Active Port Errors</strong> (Top ports with In/Out error rate &gt; 0)
                                        </label>
                                    </div>
                                    <div class="form-inline" style="margin: 4px 0 8px 20px;">
                                        <label style="font-weight: normal; font-size: 12px; margin-right: 6px;">Max error ports shown:</label>
                                        <input type="number" class="form-control input-sm" name="port_errors_limit" min="5" max="100" value="{{ (int)($currentTask['port_errors_limit'] ?? 15) }}" style="width: 80px;">
                                    </div>
                                    <div class="checkbox" style="margin-bottom: 0;">
                                        <label>
                                            <input type="checkbox" name="include_routing" value="1" {{ ($currentTask['include_routing'] ?? true) ? 'checked' : '' }}>
                                            <strong>Routing Health</strong> (BGP non-established/flapped peers, OSPF/OSPFv3 &amp; VRFs)
                                        </label>
                                    </div>
                                </div>

                                <!-- SLA Section Toggle -->
                                <div style="background-color: #eef7fb; border: 1px solid #bce8f1; padding: 14px; border-radius: 4px; margin-bottom: 15px;">
                                    <div class="checkbox" style="margin-top: 0; font-weight: bold; color: #31708f;">
                                        <label>
                                            <input type="checkbox" name="include_sla" value="1" id="includeSlaCheck" {{ !empty($currentTask['include_sla']) ? 'checked' : '' }}>
                                            <i class="fa fa-shield"></i> Include SLA &amp; Availability Summary in Email
                                        </label>
                                    </div>
                                    <div id="slaOptionsBlock" style="margin-top:10px; {{ empty($currentTask['include_sla']) ? 'display:none;' : '' }}">
                                        <div class="row">
                                            <div class="col-xs-7">
                                                <label style="font-weight:normal; font-size:12px;">Primary SLA Focus Window:</label>
                                                <select class="form-control input-sm" name="sla_window">
                                                    @foreach(['24h' => '24 Hours', '7d' => '7 Days', '30d' => '30 Days', '90d' => '90 Days (Recommended)', '365d' => '365 Days'] as $k => $lbl)
                                                        <option value="{{ $k }}" {{ ($currentTask['sla_window'] ?? '90d') === $k ? 'selected' : '' }}>{{ $lbl }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="col-xs-5">
                                                <label style="font-weight:normal; font-size:12px;">Top Devices Listed:</label>
                                                <input type="number" class="form-control input-sm" name="sla_worst_limit" value="{{ $currentTask['sla_worst_limit'] ?? 15 }}" min="5" max="100">
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Laravel Scheduler Cron Config -->
                                <div style="background-color: #fcf8e3; border: 1px solid #faebcc; padding: 15px; border-radius: 4px; margin-bottom: 15px;">
                                    <div class="checkbox" style="margin-top: 0; font-size: 15px; font-weight: bold; color: #8a6d3b;">
                                        <label>
                                            <input type="checkbox" name="cron_enabled" value="1" id="cronEnabledCheck" {{ !empty($currentTask['cron_enabled']) ? 'checked' : '' }}>
                                            <i class="fa fa-clock-o"></i> Enable Automated Schedule (Laravel Scheduler)
                                        </label>
                                    </div>

                                    <div id="cronConfigBlock" style="margin-top: 15px; {{ empty($currentTask['cron_enabled']) ? 'display:none;' : '' }}">
                                        <div class="form-group">
                                            <label style="font-weight: normal; color: #555;">Frequency Preset:</label>
                                            <select class="form-control" name="cron_preset" id="cronPresetSelect">
                                                <option value="daily" {{ ($currentTask['cron_preset'] ?? 'daily') === 'daily' ? 'selected' : '' }}>Daily</option>
                                                <option value="weekly" {{ ($currentTask['cron_preset'] ?? '') === 'weekly' ? 'selected' : '' }}>Weekly</option>
                                                <option value="monthly" {{ ($currentTask['cron_preset'] ?? '') === 'monthly' ? 'selected' : '' }}>Monthly</option>
                                                <option value="custom" {{ ($currentTask['cron_preset'] ?? '') === 'custom' ? 'selected' : '' }}>Custom Cron Expression</option>
                                            </select>
                                        </div>

                                        <div class="form-group" id="cronTimeGroup" style="{{ ($currentTask['cron_preset'] ?? 'daily') === 'custom' ? 'display:none;' : '' }}">
                                            <label style="font-weight: normal; color: #555;">Send Time (HH:MM):</label>
                                            <input type="time" class="form-control" name="cron_time" value="{{ $currentTask['cron_time'] ?? '08:00' }}">
                                        </div>

                                        <div class="form-group" id="cronDayGroup" style="{{ in_array(($currentTask['cron_preset'] ?? 'daily'), ['weekly', 'monthly'], true) ? '' : 'display:none;' }}">
                                            <label style="font-weight: normal; color: #555;">Day (Weekday 0=Sun..6=Sat, or Day of Month 1..28):</label>
                                            <input type="number" class="form-control" name="cron_day" min="0" max="31" value="{{ $currentTask['cron_day'] ?? '1' }}">
                                        </div>

                                        <div class="form-group" id="cronCustomGroup" style="{{ ($currentTask['cron_preset'] ?? '') === 'custom' ? '' : 'display:none;' }}">
                                            <label style="font-weight: normal; color: #555;">5-Field Cron Expression:</label>
                                            <input type="text" class="form-control" name="cron_expression" value="{{ $currentTask['cron_expression'] ?? '0 8 * * *' }}" placeholder="0 8 * * 1-5">
                                        </div>
                                    </div>
                                </div>

                                <button type="submit" class="btn btn-warning btn-block"><i class="fa fa-save"></i> Save Task Settings</button>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="col-md-7">
                    <div class="panel panel-primary">
                        <div class="panel-heading"><h3 class="panel-title"><i class="fa fa-plug"></i> Monitored Interfaces (Ordered)</h3></div>
                        <div class="panel-body">
                            <form action="{{ url('plugin/TrafficReporter') }}" method="GET" style="background-color: #f9fafc; padding: 15px; border-radius: 4px; margin-bottom: 20px; border: 1px solid #ebf0f5;">
<input type="hidden" name="action" value="add_port_to_task">
<input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
<div class="row">
                                    <div class="col-sm-5" style="position: relative;">
                                        <label style="font-weight: normal; color:#555;">1. Search Device / Port</label>
                                        <input type="text" id="portSearchInput" class="form-control" placeholder="Hostname, IP, ifName, alias..." autocomplete="off">
                                        <div id="portSearchResults" style="display:none; position:absolute; left:15px; right:15px; z-index:9999; background:#fff; border:1px solid #ccc; max-height:250px; overflow-y:auto; box-shadow:0 4px 8px rgba(0,0,0,0.15);"></div>
                                        <input type="hidden" id="portIdInput" name="port_id">
                                    </div>
                                    <div class="col-sm-3">
                                        <label style="font-weight: normal; color:#555;">2. Circuit / Site Label</label>
                                        <input type="text" class="form-control" id="desc1Input" name="desc1" required>
                                    </div>
                                    <div class="col-sm-2">
                                        <label style="font-weight: normal; color:#555;">3. Speed / Note</label>
                                        <input type="text" class="form-control" name="desc2" placeholder="10Gbps">
                                    </div>
                                    <div class="col-sm-2" style="padding-top: 25px;">
                                        <button type="submit" class="btn btn-primary btn-block"><i class="fa fa-plus"></i> Add</button>
                                    </div>
                                </div>
                            </form>

                            <table class="table table-hover table-striped">
                                <thead>
                                    <tr>
                                        <th>Port ID</th>
                                        <th>Circuit / Site Label</th>
                                        <th>Capacity / Note</th>
                                        <th class="text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($currentTask['ports'] as $port)
                                    <tr>
                                        <td><strong>{{ $port['id'] }}</strong></td>
                                        <td>{{ $port['desc1'] }}</td>
                                        <td><span class="label label-default">{{ $port['desc2'] ?: '-' }}</span></td>
                                        <td class="text-right" style="white-space: nowrap;">
                                            <form action="{{ url('plugin/TrafficReporter') }}" method="GET" style="display:inline;">
<input type="hidden" name="action" value="move_port_in_task">
<input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
<input type="hidden" name="port_id" value="{{ (int)$port['id'] }}">
                                                <input type="hidden" name="direction" value="up">
                                                <button type="submit" class="btn btn-xs btn-default" {{ $loop->first ? 'disabled' : '' }} title="Move Up"><i class="fa fa-arrow-up"></i></button>
                                            </form>
                                            <form action="{{ url('plugin/TrafficReporter') }}" method="GET" style="display:inline;">
<input type="hidden" name="action" value="move_port_in_task">
<input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
<input type="hidden" name="port_id" value="{{ (int)$port['id'] }}">
                                                <input type="hidden" name="direction" value="down">
                                                <button type="submit" class="btn btn-xs btn-default" {{ $loop->last ? 'disabled' : '' }} title="Move Down"><i class="fa fa-arrow-down"></i></button>
                                            </form>
                                            <button type="button" class="btn btn-xs btn-warning" onclick="openEditPortModal({{ (int)$port['id'] }}, @json($port['desc1']), @json($port['desc2'] ?? ''))"><i class="fa fa-edit"></i> Edit</button>
                                            <form action="{{ url('plugin/TrafficReporter') }}" method="GET" style="display:inline;" onsubmit="return confirm('Remove port #{{ (int)$port['id'] }}?');">
<input type="hidden" name="action" value="delete_port_from_task">
<input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
<input type="hidden" name="port_id" value="{{ (int)$port['id'] }}">
                                                <button type="submit" class="btn btn-xs btn-danger"><i class="fa fa-times"></i> Remove</button>
                                            </form>
                                        </td>
                                    </tr>
                                    @empty
                                    <tr><td colspan="4" class="text-center text-muted">No ports added yet (you can still send an SLA-only report if SLA Summary is checked).</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @endif
    </div>
</div>

<!-- Modal: Create Task -->
<div class="modal fade" id="modalAddTask" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <form action="{{ url('plugin/TrafficReporter') }}" method="GET">
<input type="hidden" name="action" value="create_task">
<div class="modal-content">
          <div class="modal-header" style="background-color: #00a65a; color: white;">
            <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
            <h4 class="modal-title"><i class="fa fa-plus"></i> Create New Report Task</h4>
          </div>
          <div class="modal-body">
             <div class="form-group">
                 <label>Task ID (letters, numbers, hyphens, underscores)</label>
                 <input type="text" class="form-control" name="task_id" pattern="[A-Za-z0-9_-]{1,64}" placeholder="wan_daily" required>
             </div>
             <div class="form-group">
                 <label>Display Name</label>
                 <input type="text" class="form-control" name="task_name" placeholder="Daily WAN & SLA Executive Report" required>
             </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-success">Create Task</button>
          </div>
        </div>
    </form>
  </div>
</div>

<!-- Modal: Clone Task -->
<div class="modal fade" id="modalCopyTask" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <form action="{{ url('plugin/TrafficReporter') }}" method="GET">
<input type="hidden" name="action" value="clone_task">
<input type="hidden" name="source_task_id" id="copySourceTaskId">
        <div class="modal-content">
          <div class="modal-header" style="background-color: #3c8dbc; color: white;">
            <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
            <h4 class="modal-title"><i class="fa fa-copy"></i> Clone Report Task</h4>
          </div>
          <div class="modal-body">
             <div class="form-group">
                 <label>Source Task ID</label>
                 <input type="text" class="form-control" id="copySourceTaskIdDisplay" disabled>
             </div>
             <div class="form-group">
                 <label>New Task ID</label>
                 <input type="text" class="form-control" name="new_task_id" id="copyNewTaskId" pattern="[A-Za-z0-9_-]{1,64}" required>
             </div>
             <div class="form-group">
                 <label>New Display Name</label>
                 <input type="text" class="form-control" name="new_task_name" id="copyNewTaskName" required>
             </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary"><i class="fa fa-copy"></i> Clone</button>
          </div>
        </div>
    </form>
  </div>
</div>

<!-- Modal: Edit Port -->
@if($currentTask)
<div class="modal fade" id="modalEditPort" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <form action="{{ url('plugin/TrafficReporter') }}" method="GET">
<input type="hidden" name="action" value="update_port_in_task">
<input type="hidden" name="task_id" value="{{ $currentTask['id'] }}">
<input type="hidden" name="port_id" id="editPortId">
        <div class="modal-content">
          <div class="modal-header" style="background-color: #f39c12; color: white;">
            <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
            <h4 class="modal-title"><i class="fa fa-edit"></i> Edit Port Labels</h4>
          </div>
          <div class="modal-body">
             <div class="form-group">
                 <label>Port ID</label>
                 <input type="text" class="form-control" id="editPortIdDisplay" disabled>
             </div>
             <div class="form-group">
                 <label>Circuit / Site Label</label>
                 <input type="text" class="form-control" name="desc1" id="editPortDesc1" required>
             </div>
             <div class="form-group">
                 <label>Capacity / Note (optional)</label>
                 <input type="text" class="form-control" name="desc2" id="editPortDesc2">
             </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-warning"><i class="fa fa-save"></i> Save Changes</button>
          </div>
        </div>
    </form>
  </div>
</div>
@endif

<!-- Modal: Live Test Send Output -->
<div class="modal fade" id="modalTestOutput" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <div class="modal-header" style="background-color: #1a1a2e; color: #00d4ff;">
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;"><span>&times;</span></button>
        <h4 class="modal-title"><i class="fa fa-paper-plane"></i> Test Send Output</h4>
      </div>
      <div class="modal-body" style="background:#0f0f23; color:#e0e0e0; padding:0;">
        <pre id="testSendPre" style="background:#0f0f23; color:#00ff88; border:none; margin:0; padding:20px; max-height:450px; overflow-y:auto; white-space:pre-wrap;"></pre>
      </div>
      <div class="modal-footer" style="background:#1a1a2e; border-top:1px solid #333;">
        <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script>
var TR_CSRF = @json(csrf_token());
var TR_SEARCH_URL = @json(url('plugin/TrafficReporter') . '?action=search_ports');

function runTestSend(postUrl, taskId) {
    if (!window.confirm('Trigger an immediate test email for task [' + taskId + ']?')) {
        return;
    }
    var pre = document.getElementById('testSendPre');
    pre.textContent = 'Generating report and sending email for [' + taskId + ']... please wait...';
    $('#modalTestOutput').modal('show');

    fetch(postUrl, { method: 'GET', credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
    .then(function (r) { return r.json(); })
    .then(function (res) {
        pre.textContent = res.output || '(No output)';
    })
    .catch(function (err) {
        pre.textContent = 'Request failed: ' + err;
    });
}

function openCopyModal(sourceId, sourceName) {
    document.getElementById('copySourceTaskId').value = sourceId;
    document.getElementById('copySourceTaskIdDisplay').value = sourceId;
    document.getElementById('copyNewTaskId').value = sourceId + '_copy';
    document.getElementById('copyNewTaskName').value = sourceName + ' (Copy)';
    $('#modalCopyTask').modal('show');
}

function openEditPortModal(portId, desc1, desc2) {
    document.getElementById('editPortId').value = portId;
    document.getElementById('editPortIdDisplay').value = portId;
    document.getElementById('editPortDesc1').value = desc1;
    document.getElementById('editPortDesc2').value = desc2;
    $('#modalEditPort').modal('show');
}

(function () {
    var modeSel = document.getElementById('gs_mail_mode');
    if (modeSel) {
        modeSel.addEventListener('change', function () {
            var v = this.value;
            document.getElementById('mailBlockLibrenms').style.display = (v === 'librenms') ? 'block' : 'none';
            document.getElementById('mailBlockLocal').style.display = (v === 'local') ? 'block' : 'none';
            document.getElementById('mailBlockCustom').style.display = (v === 'custom') ? 'block' : 'none';
            document.getElementById('senderOverrideBlock').style.display = (v === 'librenms') ? 'none' : 'block';
        });
    }

    var authChk = document.getElementById('gs_smtp_auth');
    if (authChk) {
        authChk.addEventListener('change', function () {
            document.getElementById('smtpAuthRow').style.display = this.checked ? 'block' : 'none';
        });
    }

    var slaChk = document.getElementById('includeSlaCheck');
    if (slaChk) {
        slaChk.addEventListener('change', function () {
            document.getElementById('slaOptionsBlock').style.display = this.checked ? 'block' : 'none';
        });
    }

    var cronCheck = document.getElementById('cronEnabledCheck');
    var cronBlock = document.getElementById('cronConfigBlock');
    var cronPreset = document.getElementById('cronPresetSelect');

    if (cronCheck) {
        cronCheck.addEventListener('change', function () {
            cronBlock.style.display = this.checked ? 'block' : 'none';
        });
    }

    if (cronPreset) {
        cronPreset.addEventListener('change', function () {
            var val = this.value;
            document.getElementById('cronTimeGroup').style.display = (val === 'custom') ? 'none' : 'block';
            document.getElementById('cronDayGroup').style.display = (val === 'weekly' || val === 'monthly') ? 'block' : 'none';
            document.getElementById('cronCustomGroup').style.display = (val === 'custom') ? 'block' : 'none';
        });
    }

    var searchInput = document.getElementById('portSearchInput');
    var resultsBox = document.getElementById('portSearchResults');
    var portIdInput = document.getElementById('portIdInput');
    var desc1Input = document.getElementById('desc1Input');
    var timer = null;

    if (!searchInput) return;

    searchInput.addEventListener('input', function () {
        clearTimeout(timer);
        var q = this.value.trim();
        if (q.length < 2) { resultsBox.style.display = 'none'; return; }
        timer = setTimeout(function () {
            fetch(TR_SEARCH_URL + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) { renderResults(data.results || []); })
                .catch(function () { resultsBox.style.display = 'none'; });
        }, 280);
    });

    function renderResults(results) {
        resultsBox.innerHTML = '';
        if (results.length === 0) {
            resultsBox.innerHTML = '<div style="padding:10px; color:#999; text-align:center;">No matching ports found</div>';
            resultsBox.style.display = 'block';
            return;
        }
        results.forEach(function (entry) {
            var item = document.createElement('div');
            item.style.cssText = 'padding:8px 12px; cursor:pointer; border-bottom:1px solid #eee; font-size:13px;';
            item.textContent = entry.text;
            item.addEventListener('mouseover', function () { this.style.backgroundColor = '#f5f5f5'; });
            item.addEventListener('mouseout', function () { this.style.backgroundColor = '#fff'; });
            item.addEventListener('click', function () {
                portIdInput.value = entry.id;
                searchInput.value = entry.text;
                if (desc1Input) desc1Input.value = entry.desc1 || '';
                resultsBox.style.display = 'none';
            });
            resultsBox.appendChild(item);
        });
        resultsBox.style.display = 'block';
    }

    document.addEventListener('click', function (e) {
        if (e.target !== searchInput && !resultsBox.contains(e.target)) {
            resultsBox.style.display = 'none';
        }
    });
})();
</script>
