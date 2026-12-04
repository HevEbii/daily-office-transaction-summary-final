import 'dart:convert';

import 'package:flutter/material.dart';

import '../api/api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/common.dart';

/// Structured log viewer (latest first). Supervisors and admins only.
class LogsScreen extends StatefulWidget {
  final ApiClient api;
  const LogsScreen({super.key, required this.api});

  @override
  State<LogsScreen> createState() => _LogsScreenState();
}

class _LogsScreenState extends State<LogsScreen> {
  final _view = GlobalKey<AsyncViewState<List<Map<String, dynamic>>>>();
  String? _level;
  bool _hideHttp = true;

  Future<List<Map<String, dynamic>>> _load() async {
    final res = await widget.api.get('/api/logs', {'limit': '300', 'level': ?_level});
    return (res['items'] as List).cast<Map<String, dynamic>>();
  }

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    return AsyncView<List<Map<String, dynamic>>>(
      key: _view,
      load: _load,
      autoRefresh: const Duration(seconds: 5),
      loadingLabel: 'Loading logs...',
      builder: (context, all) {
        final items = _hideHttp ? all.where((e) => e['event'] != 'http.request').toList() : all;
        return PageBody(children: [
          PageHeader(
            title: 'Structured logs',
            subtitle: 'JSON lines from the backend (also written to backend/storage/logs/structured.log).',
            actions: [
              for (final l in [null, 'INFO', 'WARN', 'ERROR'])
                ChoiceChip(
                  label: Text(l ?? 'All levels'),
                  selected: _level == l,
                  onSelected: (_) {
                    setState(() => _level = l);
                    _view.currentState?.reload();
                  },
                ),
              FilterChip(
                label: const Text('Hide HTTP requests'),
                selected: _hideHttp,
                onSelected: (v) => setState(() => _hideHttp = v),
              ),
            ],
          ),
          if (items.isEmpty)
            const Card(child: EmptyView(icon: Icons.notes, title: 'No log entries', message: 'Nothing matches this filter.'))
          else
            Card(
              child: Column(children: [
                for (var i = 0; i < items.length; i++) ...[
                  if (i > 0) const Divider(),
                  _LogTile(entry: items[i]),
                ],
              ]),
            ),
          const SizedBox(height: 8),
          Text('Showing ${items.length} of the latest ${all.length} entries.', style: t.textTheme.bodySmall),
        ]);
      },
    );
  }
}

class _LogTile extends StatelessWidget {
  final Map<String, dynamic> entry;
  const _LogTile({required this.entry});

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    final color = switch (entry['level']) {
      'ERROR' => context.status.danger,
      'WARN' => context.status.warning,
      _ => context.status.info,
    };
    return ExpansionTile(
      shape: const Border(),
      leading: Container(
        width: 52,
        padding: const EdgeInsets.symmetric(vertical: 2),
        decoration: BoxDecoration(color: color.withValues(alpha: 0.14), borderRadius: BorderRadius.circular(4)),
        child: Text(entry['level'], textAlign: TextAlign.center, style: TextStyle(color: color, fontWeight: FontWeight.w700, fontSize: 12)),
      ),
      title: Text(entry['event'], style: const TextStyle(fontFamily: 'monospace', fontWeight: FontWeight.w600)),
      subtitle: Text('${formatDateTime(entry['ts'])} · ${entry['msg']}'),
      childrenPadding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
      children: [
        Container(
          width: double.infinity,
          padding: const EdgeInsets.all(12),
          decoration: BoxDecoration(color: t.colorScheme.surfaceContainerHigh, borderRadius: BorderRadius.circular(6)),
          child: SelectableText(
            const JsonEncoder.withIndent('  ').convert(entry),
            style: const TextStyle(fontFamily: 'monospace', fontSize: 12),
          ),
        ),
      ],
    );
  }
}
