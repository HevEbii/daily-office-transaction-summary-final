import 'package:flutter/material.dart';

import '../api/api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/common.dart';

class DashboardScreen extends StatelessWidget {
  final ApiClient api;
  final void Function(String destination) onNavigate;
  const DashboardScreen({super.key, required this.api, required this.onNavigate});

  @override
  Widget build(BuildContext context) {
    return AsyncView<Map<String, dynamic>>(
      load: () => api.get('/api/dashboard'),
      autoRefresh: const Duration(seconds: 15),
      loadingLabel: 'Loading dashboard...',
      builder: (context, d) {
        final counts = Map<String, dynamic>.from(d['counts']);
        final sched = Map<String, dynamic>.from(d['scheduler']);
        final latest = d['latestSummary'] as Map<String, dynamic>?;
        final openReview = d['openReviewItems'] as int;
        final c = context.status;
        return PageBody(children: [
          PageHeader(
            title: 'Today at a glance',
            subtitle: 'Business date ${d['businessDate']} - closes at ${sched['cutoff']}',
          ),
          _StatGrid(items: [
            _Stat('Captured', counts['total'], Icons.receipt_long_outlined, Theme.of(context).colorScheme.primary),
            _Stat('Completed', counts['completed'], Icons.check_circle_outline, c.success),
            _Stat('Pending', counts['pending'], Icons.schedule, c.warning),
            _Stat('Failed', counts['failed'], Icons.error_outline, c.danger),
          ]),
          const SizedBox(height: 16),
          if (openReview > 0) ...[
            Card(
              color: Theme.of(context).colorScheme.errorContainer,
              child: ListTile(
                leading: Icon(Icons.report_problem_outlined, color: Theme.of(context).colorScheme.onErrorContainer),
                title: Text('$openReview automation ${openReview == 1 ? 'failure needs' : 'failures need'} a human decision',
                    style: TextStyle(color: Theme.of(context).colorScheme.onErrorContainer)),
                trailing: TextButton(onPressed: () => onNavigate('Automation'), child: const Text('Review')),
              ),
            ),
            const SizedBox(height: 16),
          ],
          LayoutBuilder(builder: (context, box) {
            final scheduler = _SchedulerCard(sched: sched);
            final summary = _LatestSummaryCard(summary: latest, onOpen: () => onNavigate('Summaries'));
            if (box.maxWidth < 720) {
              return Column(children: [summary, const SizedBox(height: 16), scheduler]);
            }
            return IntrinsicHeight(
              child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                Expanded(flex: 3, child: summary),
                const SizedBox(width: 16),
                Expanded(flex: 2, child: scheduler),
              ]),
            );
          }),
        ]);
      },
    );
  }
}

class _Stat {
  final String label;
  final Object? value;
  final IconData icon;
  final Color color;
  const _Stat(this.label, this.value, this.icon, this.color);
}

class _StatGrid extends StatelessWidget {
  final List<_Stat> items;
  const _StatGrid({required this.items});

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    return LayoutBuilder(builder: (context, box) {
      final cols = box.maxWidth >= 720 ? 4 : 2;
      final w = (box.maxWidth - (cols - 1) * 12) / cols;
      return Wrap(spacing: 12, runSpacing: 12, children: [
        for (final s in items)
          SizedBox(
            width: w,
            child: Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Row(children: [
                  Container(
                    padding: const EdgeInsets.all(8),
                    decoration: BoxDecoration(
                        color: s.color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(8)),
                    child: Icon(s.icon, color: s.color),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text('${s.value}', style: t.textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w700)),
                      Text(s.label, style: t.textTheme.bodySmall?.copyWith(color: t.colorScheme.onSurfaceVariant)),
                    ]),
                  ),
                ]),
              ),
            ),
          ),
      ]);
    });
  }
}

class _LatestSummaryCard extends StatelessWidget {
  final Map<String, dynamic>? summary;
  final VoidCallback onOpen;
  const _LatestSummaryCard({required this.summary, required this.onOpen});

  @override
  Widget build(BuildContext context) {
    final s = summary;
    if (s == null) {
      return const SectionCard(
        title: 'Latest daily summary',
        child: EmptyView(
          icon: Icons.summarize_outlined,
          title: 'No summary yet',
          message: 'The first summary is generated automatically after the next cutoff.',
        ),
      );
    }
    final totals = Map<String, dynamic>.from(s['totals']);
    return SectionCard(
      title: 'Latest daily summary',
      actions: [TextButton(onPressed: onOpen, child: const Text('Open'))],
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Text(s['businessDate'], style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(width: 12),
          StatusChip(s['status']),
        ]),
        const SizedBox(height: 12),
        Wrap(spacing: 24, runSpacing: 8, children: [
          _kv(context, 'Total', '${totals['total']}'),
          _kv(context, 'Completed', '${totals['completed']}'),
          _kv(context, 'Pending', '${totals['pending']}'),
          _kv(context, 'Failed', '${totals['failed']}'),
          _kv(context, 'Collected', formatMoney(s['amountCompleted'])),
        ]),
        const SizedBox(height: 12),
        Text('Generated ${formatDateTime(s['generatedAt'])} by ${s['generatedBy']}',
            style: Theme.of(context).textTheme.bodySmall),
      ]),
    );
  }
}

Widget _kv(BuildContext context, String k, String v) {
  final t = Theme.of(context);
  return Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
    Text(k, style: t.textTheme.bodySmall?.copyWith(color: t.colorScheme.onSurfaceVariant)),
    Text(v, style: t.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w600)),
  ]);
}

class _SchedulerCard extends StatelessWidget {
  final Map<String, dynamic> sched;
  const _SchedulerCard({required this.sched});

  @override
  Widget build(BuildContext context) {
    final running = (sched['running'] as List).cast<String>();
    return SectionCard(
      title: 'Scheduler',
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        _row(context, Icons.flag_outlined, 'Daily cutoff', sched['cutoff']),
        _row(context, Icons.event_outlined, 'Next cutoff', formatDateTime(sched['nextCutoffAt'])),
        _row(context, Icons.history, 'Last check', formatTime(sched['lastTickAt'])),
        _row(context, Icons.update, 'Next check', formatTime(sched['nextTickAt'])),
        _row(context, Icons.sync, 'Running now', running.isEmpty ? 'Idle' : running.join(', ')),
      ]),
    );
  }

  Widget _row(BuildContext context, IconData icon, String label, String value) {
    final t = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      // The value may wrap: at tablet width the card is only about 250 px wide (Week 15, HL-08).
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Icon(icon, size: 18, color: t.colorScheme.onSurfaceVariant),
        const SizedBox(width: 8),
        Expanded(flex: 2, child: Text(label, style: t.textTheme.bodyMedium)),
        const SizedBox(width: 8),
        Flexible(
          flex: 3,
          child: Text(value,
              textAlign: TextAlign.end, style: t.textTheme.bodyMedium?.copyWith(fontWeight: FontWeight.w600)),
        ),
      ]),
    );
  }
}
