import 'package:flutter/material.dart';

import '../api/api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/common.dart';

class _AutomationData {
  final List<Map<String, dynamic>> jobs;
  final List<Map<String, dynamic>> review;
  final Map<String, dynamic>? faults;
  final Map<String, dynamic>? workers;   // Week 17 (F-05): GET /api/health/workers
  _AutomationData(this.jobs, this.review, this.faults, this.workers);
}

/// Week 17 (UAT finding F-05): shown when the queue worker or the scheduler is not progressing.
class _WorkersWarning extends StatelessWidget {
  final Map<String, dynamic> w;
  const _WorkersWarning(this.w);

  @override
  Widget build(BuildContext context) {
    final c = Theme.of(context).colorScheme;
    final parts = [
      if (w['queue'] != 'ok') 'the queue worker (${w['queue']})',
      if (w['scheduler'] != 'ok') 'the scheduler (${w['scheduler']})',
    ];
    return Card(
      color: c.errorContainer,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(Icons.warning_amber_rounded, color: c.onErrorContainer),
          const SizedBox(width: 12),
          Expanded(
            child: Text(
              'Background work is not progressing: ${parts.isEmpty ? 'its state cannot be read' : parts.join(' and ')}. '
              'Summaries will not be generated or delivered until the operator restarts the queue worker '
              '(Recovery instructions R3/R4). Capturing transactions is not affected.',
              style: TextStyle(color: c.onErrorContainer),
            ),
          ),
        ]),
      ),
    );
  }
}

/// Job runs with their attempts, the manual-review queue for permanent
/// failures, and (admin only) the demo fault-injection panel.
class AutomationScreen extends StatefulWidget {
  final ApiClient api;
  const AutomationScreen({super.key, required this.api});

  @override
  State<AutomationScreen> createState() => _AutomationScreenState();
}

class _AutomationScreenState extends State<AutomationScreen> {
  final _view = GlobalKey<AsyncViewState<_AutomationData>>();

  Future<_AutomationData> _load() async {
    final api = widget.api;
    final results = await Future.wait([
      api.get('/api/jobs'),
      api.get('/api/review-items'),
      if (api.identity!.isAdmin) api.get('/api/dev/faults').catchError((_) => <String, dynamic>{}),
    ]);
    final workers = await api.workersStatus();
    return _AutomationData(
      (results[0]['items'] as List).cast<Map<String, dynamic>>(),
      (results[1]['items'] as List).cast<Map<String, dynamic>>(),
      results.length > 2 && results[2].isNotEmpty ? results[2] : null,
      workers,
    );
  }

  Future<void> _resolve(Map<String, dynamic> item, String action) async {
    final note = await showDialog<String>(
      context: context,
      builder: (_) => _ResolveDialog(action: action, item: item),
    );
    if (note == null) return;
    try {
      await widget.api.post('/api/review-items/${item['id']}/resolve', {'action': action, 'note': note});
      if (!mounted) return;
      showResult(context, action == 'retry' ? 'Retry started for ${item['businessDate']}.' : 'Item dismissed.');
      _view.currentState?.reload();
    } catch (e) {
      if (mounted) showResult(context, errorText(e), error: true);
    }
  }

  Future<void> _setFault(String stage, String mode) async {
    try {
      await widget.api.put('/api/dev/faults', {stage: mode});
      if (!mounted) return;
      showResult(context, 'Fault for $stage set to ${humanize(mode)}.');
      _view.currentState?.reload();
    } catch (e) {
      if (mounted) showResult(context, errorText(e), error: true);
    }
  }

  Future<void> _seed() async {
    try {
      final res = await widget.api.post('/api/dev/seed');
      if (!mounted) return;
      showResult(context, 'Created ${res['created']} sample transactions for ${res['businessDate']}. '
          'The scheduler will summarize it on its next check.');
      _view.currentState?.reload();
    } catch (e) {
      if (mounted) showResult(context, errorText(e), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final id = widget.api.identity!;
    return AsyncView<_AutomationData>(
      key: _view,
      load: _load,
      autoRefresh: const Duration(seconds: 3),
      loadingLabel: 'Loading automation status...',
      builder: (context, d) {
        final open = d.review.where((r) => r['status'] == 'open').toList();
        final closed = d.review.where((r) => r['status'] != 'open').toList();
        return PageBody(children: [
          PageHeader(
            title: 'Automation',
            subtitle: 'Scheduled aggregation runs, retries, and failures waiting for a person. Refreshes every 3 seconds.',
            actions: [
              IconButton(tooltip: 'Refresh', onPressed: () => _view.currentState?.reload(), icon: const Icon(Icons.refresh)),
            ],
          ),
          // Week 17 (UAT finding F-05): the app itself says when background work has stopped.
          if (d.workers != null && d.workers!['status'] != 'ok') _WorkersWarning(d.workers!),
          SectionCard(
            title: 'Manual review queue (${open.length} open)',
            child: open.isEmpty
                ? const EmptyView(
                    icon: Icons.verified_outlined,
                    title: 'Nothing waiting',
                    message: 'Permanent failures and exhausted retries appear here for a decision.',
                  )
                : Column(children: [
                    for (final r in open)
                      _ReviewTile(
                        item: r,
                        canResolve: id.canRunJobs,
                        onRetry: () => _resolve(r, 'retry'),
                        onDismiss: () => _resolve(r, 'dismiss'),
                      ),
                  ]),
          ),
          const SizedBox(height: 16),
          SectionCard(
            title: 'Job runs',
            child: d.jobs.isEmpty
                ? const EmptyView(
                    icon: Icons.schedule,
                    title: 'No runs yet',
                    message: 'The scheduler starts a run after each daily cutoff.',
                  )
                : Column(children: [for (final j in d.jobs) _JobTile(job: j)]),
          ),
          if (closed.isNotEmpty) ...[
            const SizedBox(height: 16),
            SectionCard(
              title: 'Resolved review items',
              child: Column(children: [
                for (final r in closed)
                  ListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    title: Text('${r['businessDate']} · ${r['errorCode']}'),
                    subtitle: Text('${humanize(r['status'])} by ${r['resolvedBy']} on ${formatDateTime(r['resolvedAt'])}'
                        '${r['note'] != null ? ' - "${r['note']}"' : ''}'),
                    trailing: StatusChip(r['status']),
                  ),
              ]),
            ),
          ],
          if (d.faults != null) ...[
            const SizedBox(height: 16),
            _FaultPanel(faults: d.faults!, onSet: _setFault, onSeed: _seed),
          ],
        ]);
      },
    );
  }
}

class _ReviewTile extends StatelessWidget {
  final Map<String, dynamic> item;
  final bool canResolve;
  final VoidCallback onRetry;
  final VoidCallback onDismiss;
  const _ReviewTile({required this.item, required this.canResolve, required this.onRetry, required this.onDismiss});

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        border: Border.all(color: context.status.danger.withValues(alpha: 0.5)),
        borderRadius: BorderRadius.circular(8),
        color: context.status.danger.withValues(alpha: 0.06),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Wrap(spacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
          Icon(Icons.report_problem_outlined, color: context.status.danger, size: 20),
          Text('${item['businessDate']} · ${humanize(item['stage'])} stage',
              style: t.textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w600)),
          Text(item['errorCode'], style: t.textTheme.labelMedium?.copyWith(fontFamily: 'monospace')),
        ]),
        const SizedBox(height: 6),
        Text(item['message']),
        const SizedBox(height: 4),
        Text('After ${item['attempts']} attempt(s) · ${formatDateTime(item['createdAt'])} · Job ${item['jobRunId']}',
            style: t.textTheme.bodySmall),
        if (canResolve) ...[
          const SizedBox(height: 8),
          Wrap(spacing: 8, children: [
            FilledButton.tonalIcon(onPressed: onRetry, icon: const Icon(Icons.replay), label: const Text('Fix confirmed - retry')),
            TextButton(onPressed: onDismiss, child: const Text('Dismiss with note')),
          ]),
        ] else
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text('A supervisor or administrator must resolve this.', style: t.textTheme.bodySmall),
          ),
      ]),
    );
  }
}

class _JobTile extends StatelessWidget {
  final Map<String, dynamic> job;
  const _JobTile({required this.job});

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    final attempts = (job['attempts'] as List).cast<Map<String, dynamic>>();
    return ExpansionTile(
      tilePadding: EdgeInsets.zero,
      shape: const Border(),
      title: Wrap(spacing: 10, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
        Text(job['businessDate'], style: const TextStyle(fontWeight: FontWeight.w600)),
        StatusChip(job['status']),
        Text(humanize(job['trigger']), style: t.textTheme.bodySmall),
      ]),
      subtitle: Text('${formatDateTime(job['startedAt'])} · ${attempts.length} attempt(s)'
          '${job['outcome'] != null ? '\n${job['outcome']}' : ''}'),
      children: [
        if (attempts.isEmpty)
          const ListTile(dense: true, title: Text('No attempts (run was skipped).'))
        else
          for (final a in attempts)
            ListTile(
              dense: true,
              leading: Icon(
                a['outcome'] == 'succeeded'
                    ? Icons.check
                    : a['outcome'] == 'running'
                        ? Icons.more_horiz
                        : Icons.close,
                color: a['outcome'] == 'succeeded'
                    ? context.status.success
                    : a['outcome'] == 'running'
                        ? context.status.warning
                        : context.status.danger,
              ),
              title: Text('${humanize(a['stage'])} · attempt ${a['attempt']} · ${a['outcome']}'),
              subtitle: a['errorCode'] == null
                  ? Text(formatTime(a['startedAt']))
                  : Text('${a['errorCode']}: ${a['error']}'
                      '${a['nextDelayMs'] != null ? '\nRetrying in ${(a['nextDelayMs'] / 1000).toStringAsFixed(1)} s' : '\nNot retried'}'),
            ),
        SelectableText('Correlation ID: ${job['correlationId']}', style: t.textTheme.bodySmall),
        const SizedBox(height: 8),
      ],
    );
  }
}

class _FaultPanel extends StatelessWidget {
  final Map<String, dynamic> faults;
  final void Function(String stage, String mode) onSet;
  final VoidCallback onSeed;
  const _FaultPanel({required this.faults, required this.onSet, required this.onSeed});

  @override
  Widget build(BuildContext context) {
    final modes = Map<String, dynamic>.from(faults['modes']);
    final available = (faults['available'] as List).cast<String>();
    return SectionCard(
      title: 'Demo tools (admin)',
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('Inject failures to produce evidence of retry, recovery, and manual review. '
            'Disabled in deployment with DOTS_DEV_TOOLS=false.',
            style: Theme.of(context).textTheme.bodySmall),
        const SizedBox(height: 12),
        Wrap(spacing: 16, runSpacing: 12, children: [
          for (final stage in modes.keys)
            SizedBox(
              width: 260,
              child: DropdownButtonFormField<String>(
                initialValue: modes[stage],
                decoration: InputDecoration(labelText: '${humanize(stage)} fault'),
                items: [for (final m in available) DropdownMenuItem(value: m, child: Text(humanize(m)))],
                onChanged: (m) => onSet(stage, m!),
              ),
            ),
        ]),
        const SizedBox(height: 12),
        OutlinedButton.icon(
          onPressed: onSeed,
          icon: const Icon(Icons.dataset_outlined),
          label: const Text('Add sample transactions for the last closed day'),
        ),
      ]),
    );
  }
}

class _ResolveDialog extends StatefulWidget {
  final String action;
  final Map<String, dynamic> item;
  const _ResolveDialog({required this.action, required this.item});

  @override
  State<_ResolveDialog> createState() => _ResolveDialogState();
}

class _ResolveDialogState extends State<_ResolveDialog> {
  final _note = TextEditingController();
  final _form = GlobalKey<FormState>();

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final retry = widget.action == 'retry';
    return AlertDialog(
      title: Text(retry ? 'Retry after fixing the cause' : 'Dismiss failure'),
      content: SizedBox(
        width: 420,
        child: Form(
          key: _form,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(retry
                ? 'Confirm the cause of ${widget.item['errorCode']} was fixed. A new run will start for ${widget.item['businessDate']}.'
                : 'The summary for ${widget.item['businessDate']} will stay undelivered. Record why.'),
            const SizedBox(height: 12),
            TextFormField(
              controller: _note,
              maxLength: 200,
              decoration: InputDecoration(labelText: retry ? 'What was fixed? (optional)' : 'Reason (required)'),
              validator: (v) => !retry && (v?.trim().length ?? 0) < 5 ? 'At least 5 characters.' : null,
            ),
          ]),
        ),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')),
        FilledButton(
          onPressed: () {
            if (_form.currentState!.validate()) Navigator.pop(context, _note.text.trim());
          },
          child: Text(retry ? 'Retry now' : 'Dismiss'),
        ),
      ],
    );
  }
}
