import 'package:flutter/material.dart';

import '../api/api_client.dart';
import '../theme/theme_controller.dart';
import 'automation_screen.dart';
import 'dashboard_screen.dart';
import 'logs_screen.dart';
import 'summaries_screen.dart';
import 'transactions_screen.dart';

class _Dest {
  final String label;
  final IconData icon;
  final IconData selectedIcon;
  final bool Function(Identity) visible;
  const _Dest(this.label, this.icon, this.selectedIcon, this.visible);
}

bool _all(Identity _) => true;
bool _supervisorUp(Identity i) => i.role != 'staff';

const _destinations = [
  _Dest('Dashboard', Icons.dashboard_outlined, Icons.dashboard, _all),
  _Dest('Transactions', Icons.receipt_long_outlined, Icons.receipt_long, _all),
  _Dest('Summaries', Icons.summarize_outlined, Icons.summarize, _all),
  _Dest('Automation', Icons.sync_problem_outlined, Icons.sync_problem, _all),
  _Dest('Logs', Icons.terminal_outlined, Icons.terminal, _supervisorUp),
];

/// Responsive shell: navigation rail on wide screens, bottom bar on narrow.
class AppShell extends StatefulWidget {
  final ApiClient api;
  final VoidCallback onSignOut;
  const AppShell({super.key, required this.api, required this.onSignOut});

  @override
  State<AppShell> createState() => _AppShellState();
}

class _AppShellState extends State<AppShell> {
  int _index = 0;

  void go(String label) {
    final dests = _visible;
    final i = dests.indexWhere((d) => d.label == label);
    if (i >= 0) setState(() => _index = i);
  }

  List<_Dest> get _visible => _destinations.where((d) => d.visible(widget.api.identity!)).toList();

  Widget _page(String label) => switch (label) {
        'Dashboard' => DashboardScreen(api: widget.api, onNavigate: go),
        'Transactions' => TransactionsScreen(api: widget.api),
        'Summaries' => SummariesScreen(api: widget.api),
        'Automation' => AutomationScreen(api: widget.api),
        _ => LogsScreen(api: widget.api),
      };

  @override
  Widget build(BuildContext context) {
    final dests = _visible;
    if (_index >= dests.length) _index = 0;
    final wide = MediaQuery.sizeOf(context).width >= 900;
    final id = widget.api.identity!;
    final t = Theme.of(context);

    final body = KeyedSubtree(key: ValueKey(dests[_index].label), child: _page(dests[_index].label));

    return Scaffold(
      appBar: AppBar(
        title: Row(children: [
          const Icon(Icons.assessment_outlined),
          const SizedBox(width: 10),
          Flexible(child: Text(wide ? 'Daily Office Transaction Summary' : 'DOTS', overflow: TextOverflow.ellipsis)),
        ]),
        actions: [
          if (MediaQuery.sizeOf(context).width >= 600)
            Padding(
              padding: const EdgeInsets.only(right: 8),
              child: Center(
                child: Text('${id.name} - ${id.role}',
                    style: t.appBarTheme.titleTextStyle?.copyWith(fontSize: 14, fontWeight: FontWeight.w400)),
              ),
            ),
          const ThemeToggleButton(),
          IconButton(tooltip: 'Sign out', onPressed: widget.onSignOut, icon: const Icon(Icons.logout)),
          const SizedBox(width: 8),
        ],
      ),
      body: wide
          ? Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              NavigationRail(
                selectedIndex: _index,
                onDestinationSelected: (i) => setState(() => _index = i),
                labelType: NavigationRailLabelType.all,
                destinations: [
                  for (final d in dests)
                    NavigationRailDestination(
                        icon: Icon(d.icon), selectedIcon: Icon(d.selectedIcon), label: Text(d.label)),
                ],
              ),
              const VerticalDivider(width: 1),
              Expanded(child: body),
            ])
          : body,
      bottomNavigationBar: wide
          ? null
          : NavigationBar(
              selectedIndex: _index,
              onDestinationSelected: (i) => setState(() => _index = i),
              labelBehavior: NavigationDestinationLabelBehavior.onlyShowSelected,
              destinations: [
                for (final d in dests)
                  NavigationDestination(icon: Icon(d.icon), selectedIcon: Icon(d.selectedIcon), label: d.label),
              ],
            ),
    );
  }
}
