import 'package:flutter/material.dart';

import '../api/api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/common.dart';

class SummariesScreen extends StatefulWidget {
  final ApiClient api;
  const SummariesScreen({super.key, required this.api});

  @override
  State<SummariesScreen> createState() => _SummariesScreenState();
}

class _SummariesScreenState extends State<SummariesScreen> {
  final _list = GlobalKey<AsyncViewState<List<Map<String, dynamic>>>>();
  String? _selected;

  Future<List<Map<String, dynamic>>> _load() async {
    final res = await widget.api.get('/api/summaries');
    return (res['items'] as List).cast<Map<String, dynamic>>();
  }

  Future<void> _runForDate() async {
    final date = await showDialog<String>(context: context, builder: (_) => const _RunDialog());
    if (date == null || !mounted) return;
    try {
      final run = await widget.api.post('/api/summaries/$date/run');
      if (!mounted) return;
      showResult(
          context,
          run['status'] == 'skipped'
              ? 'Not run: ${run['outcome']}'
              : 'Summary run started for $date. Follow it on the Automation page.');
      Future<void>.delayed(const Duration(seconds: 2), () => _list.currentState?.reload());
    } catch (e) {
      if (mounted) showResult(context, errorText(e), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final id = widget.api.identity!;
    return AsyncView<List<Map<String, dynamic>>>(
      key: _list,
      load: _load,
      autoRefresh: const Duration(seconds: 10),
      loadingLabel: 'Loading summaries...',
      builder: (context, items) {
        final header = PageHeader(
          title: 'Daily summaries',
          subtitle: 'One summary per business date, generated after cutoff and delivered to the supervisor.',
          actions: [
            if (id.canRunJobs)
              OutlinedButton.icon(
                  onPressed: _runForDate, icon: const Icon(Icons.play_arrow_outlined), label: const Text('Run for a date')),
          ],
        );
        if (items.isEmpty) {
          return PageBody(children: [
            header,
            const Card(
              child: EmptyView(
                icon: Icons.summarize_outlined,
                title: 'No summaries yet',
                message: 'Summaries appear here after the scheduler runs at the daily cutoff.',
              ),
            ),
          ]);
        }
        final selected = items.firstWhere((s) => s['businessDate'] == _selected, orElse: () => items.first);
        final wide = MediaQuery.sizeOf(context).width >= 1000;
        final list = Card(
          child: Column(children: [
            for (var i = 0; i < items.length; i++) ...[
              if (i > 0) const Divider(),
              ListTile(
                selected: wide && items[i]['businessDate'] == selected['businessDate'],
                title: Text(items[i]['businessDate'], style: const TextStyle(fontWeight: FontWeight.w600)),
                subtitle: Text('${items[i]['totals']['total']} transactions · v${items[i]['version']}'),
                trailing: StatusChip(items[i]['status']),
                onTap: () {
                  if (wide) {
                    setState(() => _selected = items[i]['businessDate']);
                  } else {
                    Navigator.push(
                      context,
                      MaterialPageRoute(
                        builder: (_) => Scaffold(
                          appBar: AppBar(title: Text('Summary ${items[i]['businessDate']}')),
                          body: PageBody(children: [
                            SummaryDetail(api: widget.api, summary: items[i], onChanged: () => _list.currentState?.reload()),
                          ]),
                        ),
                      ),
                    );
                  }
                },
              ),
            ],
          ]),
        );
        if (!wide) return PageBody(children: [header, list]);
        return PageBody(children: [
          header,
          Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            SizedBox(width: 320, child: list),
            const SizedBox(width: 16),
            Expanded(
              child: SummaryDetail(
                key: ValueKey('${selected['businessDate']}-${selected['status']}-${selected['version']}'),
                api: widget.api,
                summary: selected,
                onChanged: () => _list.currentState?.reload(),
              ),
            ),
          ]),
        ]);
      },
    );
  }
}

class SummaryDetail extends StatefulWidget {
  final ApiClient api;
  final Map<String, dynamic> summary;
  final VoidCallback onChanged;
  const SummaryDetail({super.key, required this.api, required this.summary, required this.onChanged});

  @override
  State<SummaryDetail> createState() => _SummaryDetailState();
}

class _SummaryDetailState extends State<SummaryDetail> {
  late Map<String, dynamic> s = widget.summary;
  bool _busy = false;

  Future<void> _acknowledge() async {
    final note = await showDialog<String>(context: context, builder: (_) => const _AckDialog());
    if (note == null) return;
    setState(() => _busy = true);
    try {
      final res = await widget.api.post('/api/summaries/${s['businessDate']}/acknowledge', {'note': note});
      if (!mounted) return;
      setState(() => s = res);
      showResult(context, 'Summary for ${s['businessDate']} acknowledged.');
      widget.onChanged();
    } catch (e) {
      if (mounted) showResult(context, errorText(e), error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _regenerate() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Regenerate summary?'),
        content: Text('This rebuilds the ${s['businessDate']} summary from current transaction data as '
            'version ${(s['version'] as int) + 1} and delivers it again.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Cancel')),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: const Text('Regenerate')),
        ],
      ),
    );
    if (ok != true) return;
    try {
      await widget.api.post('/api/summaries/${s['businessDate']}/run', {'force': true});
      if (!mounted) return;
      showResult(context, 'Regeneration started.');
      Future<void>.delayed(const Duration(seconds: 2), widget.onChanged);
    } catch (e) {
      if (mounted) showResult(context, errorText(e), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final id = widget.api.identity!;
    final t = Theme.of(context);
    final c = context.status;
    final totals = Map<String, dynamic>.from(s['totals']);
    final byCat = Map<String, dynamic>.from(s['byCategory']);
    final exceptions = (s['exceptions'] as List).cast<Map<String, dynamic>>();

    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      SectionCard(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Wrap(spacing: 12, runSpacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
            Text('Business date ${s['businessDate']}', style: t.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w600)),
            StatusChip(s['status']),
            Text('v${s['version']}', style: t.textTheme.bodySmall),
          ]),
          const SizedBox(height: 4),
          Text('Generated ${formatDateTime(s['generatedAt'])} by ${s['generatedBy']}'
              '${s['deliveredAt'] != null ? ' · Delivered ${formatDateTime(s['deliveredAt'])}' : ''}',
              style: t.textTheme.bodySmall),
          if (s['acknowledgedBy'] != null) ...[
            const SizedBox(height: 4),
            Text('Acknowledged by ${s['acknowledgedBy']} on ${formatDateTime(s['acknowledgedAt'])}'
                '${s['acknowledgementNote'] != null ? ' - "${s['acknowledgementNote']}"' : ''}',
                style: t.textTheme.bodySmall?.copyWith(color: c.success)),
          ],
          if (s['status'] == 'delivery_failed') ...[
            const SizedBox(height: 8),
            // Week 17 (UAT finding F-03): "permanently" was wrong after temporary failures, and gave no way forward.
            Text('Delivery to the head office did not succeed after its automatic retries. '
                'A supervisor can send it again: Automation > Manual review queue > Fix confirmed - retry.',
                style: TextStyle(color: t.colorScheme.error)),
          ],
          const SizedBox(height: 16),
          Wrap(spacing: 28, runSpacing: 12, children: [
            _metric(context, 'Total', '${totals['total']}', t.colorScheme.primary),
            _metric(context, 'Completed', '${totals['completed']}', c.success),
            _metric(context, 'Pending', '${totals['pending']}', c.warning),
            _metric(context, 'Failed', '${totals['failed']}', c.danger),
            _metric(context, 'Amount collected', formatMoney(s['amountCompleted']), t.colorScheme.onSurface),
          ]),
          const SizedBox(height: 16),
          Wrap(spacing: 8, runSpacing: 8, children: [
            if (id.canAcknowledge && s['status'] == 'delivered')
              FilledButton.icon(
                key: const Key('ack-button'),
                onPressed: _busy ? null : _acknowledge,
                icon: const Icon(Icons.task_alt),
                label: const Text('Acknowledge'),
              ),
            if (id.isAdmin && s['status'] != 'acknowledged')
              OutlinedButton.icon(onPressed: _regenerate, icon: const Icon(Icons.refresh), label: const Text('Regenerate')),
          ]),
        ]),
      ),
      const SizedBox(height: 16),
      SectionCard(
        title: 'By category',
        child: byCat.isEmpty
            ? const Text('No transactions on this business date.')
            : SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                child: DataTable(
                  columns: const [
                    DataColumn(label: Text('Category')),
                    DataColumn(label: Text('Completed'), numeric: true),
                    DataColumn(label: Text('Pending'), numeric: true),
                    DataColumn(label: Text('Failed'), numeric: true),
                    DataColumn(label: Text('Amount'), numeric: true),
                  ],
                  rows: [
                    for (final e in byCat.entries)
                      DataRow(cells: [
                        DataCell(Text(e.key)),
                        DataCell(Text('${e.value['completed']}')),
                        DataCell(Text('${e.value['pending']}')),
                        DataCell(Text('${e.value['failed']}')),
                        DataCell(Text(formatMoney(e.value['amount']))),
                      ]),
                  ],
                ),
              ),
      ),
      const SizedBox(height: 16),
      SectionCard(
        title: 'Exceptions (${exceptions.length})',
        child: exceptions.isEmpty
            ? Text('No failed or pending transactions at cutoff.', style: TextStyle(color: c.success))
            : Column(children: [
                for (final x in exceptions)
                  ListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    leading: Icon(
                      x['kind'] == 'failed_transaction' ? Icons.error_outline : Icons.schedule,
                      color: x['kind'] == 'failed_transaction' ? c.danger : c.warning,
                    ),
                    title: Text('${x['reference']} · ${x['category']}'),
                    subtitle: Text('${humanize(x['kind'])}: ${x['detail']}'),
                  ),
              ]),
      ),
    ]);
  }

  Widget _metric(BuildContext context, String label, String value, Color color) {
    final t = Theme.of(context);
    return Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
      Text(label, style: t.textTheme.bodySmall?.copyWith(color: t.colorScheme.onSurfaceVariant)),
      Text(value, style: t.textTheme.titleLarge?.copyWith(color: color, fontWeight: FontWeight.w700)),
    ]);
  }
}

class _AckDialog extends StatefulWidget {
  const _AckDialog();
  @override
  State<_AckDialog> createState() => _AckDialogState();
}

class _AckDialogState extends State<_AckDialog> {
  final _note = TextEditingController();

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        title: const Text('Acknowledge summary'),
        content: SizedBox(
          width: 400,
          child: TextField(
            controller: _note,
            maxLength: 300,
            maxLines: 3,
            decoration: const InputDecoration(labelText: 'Review note (optional)'),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')),
          FilledButton(onPressed: () => Navigator.pop(context, _note.text.trim()), child: const Text('Acknowledge')),
        ],
      );
}

class _RunDialog extends StatefulWidget {
  const _RunDialog();
  @override
  State<_RunDialog> createState() => _RunDialogState();
}

class _RunDialogState extends State<_RunDialog> {
  DateTime _date = DateTime.now().subtract(const Duration(days: 1));

  String get _key =>
      '${_date.year}-${_date.month.toString().padLeft(2, '0')}-${_date.day.toString().padLeft(2, '0')}';

  @override
  Widget build(BuildContext context) => AlertDialog(
        title: const Text('Run summary for a date'),
        content: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          const Text('Use this when the scheduled run was missed. Dates that already have a delivered '
              'summary are skipped (duplicate prevention).'),
          const SizedBox(height: 16),
          OutlinedButton.icon(
            icon: const Icon(Icons.calendar_today_outlined),
            label: Text(_key),
            onPressed: () async {
              final picked = await showDatePicker(
                context: context,
                initialDate: _date,
                firstDate: DateTime.now().subtract(const Duration(days: 60)),
                lastDate: DateTime.now(),
              );
              if (picked != null) setState(() => _date = picked);
            },
          ),
        ]),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')),
          FilledButton(onPressed: () => Navigator.pop(context, _key), child: const Text('Run')),
        ],
      );
}
