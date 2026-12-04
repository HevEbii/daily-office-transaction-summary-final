import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../api/api_client.dart';
import '../widgets/common.dart';

class TransactionsScreen extends StatefulWidget {
  final ApiClient api;
  const TransactionsScreen({super.key, required this.api});

  @override
  State<TransactionsScreen> createState() => _TransactionsScreenState();
}

class _TransactionsScreenState extends State<TransactionsScreen> {
  final _list = GlobalKey<AsyncViewState<List<Map<String, dynamic>>>>();
  String? _status;
  String _dateScope = 'today';
  Map<String, dynamic>? _config;

  @override
  void initState() {
    super.initState();
    widget.api.get('/api/config').then((c) {
      if (mounted) setState(() => _config = c);
    }).catchError((_) {});
  }

  Future<List<Map<String, dynamic>>> _load() async {
    final dash = _dateScope == 'today' ? await widget.api.get('/api/dashboard') : null;
    final res = await widget.api.get('/api/transactions', {
      if (dash != null) 'date': dash['businessDate'] as String,
      'status': ?_status,
    });
    return (res['items'] as List).cast<Map<String, dynamic>>();
  }

  Future<void> _capture() async {
    final cfg = _config;
    if (cfg == null) {
      showResult(context, 'Still loading the form settings. Try again in a moment.', error: true);
      return;
    }
    final created = await showDialog<Map<String, dynamic>>(
      context: context,
      builder: (_) => _CaptureDialog(api: widget.api, config: cfg),
    );
    if (created != null && mounted) {
      showResult(
          context,
          created['replayed'] == true
              ? 'Reference ${created['reference']} was already captured - no duplicate created.'
              : 'Captured ${created['reference']} (${created['category']}).');
      _list.currentState?.reload();
    }
  }

  /// Week 17 (UAT finding F-04): who captured and changed this transaction, and when (the audit trail).
  Future<void> _showHistory(Map<String, dynamic> t) async {
    await showDialog<void>(context: context, builder: (_) => _HistoryDialog(api: widget.api, txn: t));
  }

  Future<void> _changeStatus(Map<String, dynamic> t, String to) async {
    String? reason;
    if (to == 'failed') {
      reason = await _askReason(context);
      if (reason == null) return;
    }
    try {
      await widget.api.patch('/api/transactions/${t['id']}/status', {'status': to, 'failureReason': ?reason});
      if (!mounted) return;
      showResult(context, '${t['reference']} marked $to.');
      _list.currentState?.reload();
    } catch (e) {
      if (mounted) showResult(context, errorText(e), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final id = widget.api.identity!;
    return Column(children: [
      Padding(
        padding: EdgeInsets.fromLTRB(MediaQuery.sizeOf(context).width < 600 ? 16 : 24, 24, 24, 0),
        child: Align(
          alignment: Alignment.topCenter,
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 1200),
            child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              PageHeader(
                title: 'Transactions',
                subtitle: 'Captured items are classified automatically and assigned to a business date.',
                actions: [
                  if (id.canCapture)
                    FilledButton.icon(
                      key: const Key('capture-button'),
                      onPressed: _capture,
                      icon: const Icon(Icons.add),
                      label: const Text('Capture transaction'),
                    ),
                ],
              ),
              Wrap(spacing: 8, runSpacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
                SegmentedButton<String>(
                  segments: const [
                    ButtonSegment(value: 'today', label: Text('Today')),
                    ButtonSegment(value: 'all', label: Text('All dates')),
                  ],
                  selected: {_dateScope},
                  onSelectionChanged: (s) {
                    setState(() => _dateScope = s.first);
                    _list.currentState?.reload();
                  },
                ),
                for (final s in [null, 'pending', 'completed', 'failed'])
                  FilterChip(
                    label: Text(s == null ? 'Any status' : humanize(s)),
                    selected: _status == s,
                    onSelected: (_) {
                      setState(() => _status = s);
                      _list.currentState?.reload();
                    },
                  ),
              ]),
              const SizedBox(height: 12),
            ]),
          ),
        ),
      ),
      Expanded(
        child: AsyncView<List<Map<String, dynamic>>>(
          key: _list,
          load: _load,
          loadingLabel: 'Loading transactions...',
          builder: (context, items) {
            if (items.isEmpty) {
              return EmptyView(
                icon: Icons.inbox_outlined,
                title: 'No transactions',
                message: _status == null
                    ? 'Nothing has been captured for this period yet.'
                    : 'No ${_status!} transactions for this period.',
                action: id.canCapture
                    ? OutlinedButton.icon(onPressed: _capture, icon: const Icon(Icons.add), label: const Text('Capture one'))
                    : null,
              );
            }
            return PageBody(children: [
              Card(
                child: Column(children: [
                  for (var i = 0; i < items.length; i++) ...[
                    if (i > 0) const Divider(),
                    _TxnTile(
                      txn: items[i],
                      canEdit: id.canCapture,
                      onChange: (to) => _changeStatus(items[i], to),
                      onHistory: id.canViewAudit ? () => _showHistory(items[i]) : null,
                    ),
                  ],
                ]),
              ),
            ]);
          },
        ),
      ),
    ]);
  }
}

class _TxnTile extends StatelessWidget {
  final Map<String, dynamic> txn;
  final bool canEdit;
  final void Function(String to) onChange;
  final VoidCallback? onHistory;
  const _TxnTile({required this.txn, required this.canEdit, required this.onChange, this.onHistory});

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    final pending = txn['status'] == 'pending';
    final meta = [
      txn['category'],
      humanize(txn['type']),
      if (txn['amount'] != null) formatMoney(txn['amount']),
      'Business date ${txn['businessDate']}',
      'by ${txn['capturedBy']} at ${formatTime(txn['capturedAt'])}',
    ].join('  ·  ');
    return ListTile(
      contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
      title: Wrap(spacing: 10, crossAxisAlignment: WrapCrossAlignment.center, children: [
        Text(txn['reference'], style: const TextStyle(fontWeight: FontWeight.w600)),
        StatusChip(txn['status']),
      ]),
      subtitle: Padding(
        padding: const EdgeInsets.only(top: 4),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(meta),
          if ((txn['description'] as String?)?.isNotEmpty == true) Text(txn['description']),
          if (txn['failureReason'] != null)
            Text('Reason: ${txn['failureReason']}', style: TextStyle(color: t.colorScheme.error)),
        ]),
      ),
      trailing: Row(mainAxisSize: MainAxisSize.min, children: [
        if (onHistory != null)
          IconButton(
              key: Key('history-${txn['id']}'),
              tooltip: 'History',
              onPressed: onHistory,
              icon: const Icon(Icons.history)),
        if (canEdit && pending)
          PopupMenuButton<String>(
            tooltip: 'Change status',
            onSelected: onChange,
            itemBuilder: (_) => const [
              PopupMenuItem(value: 'completed', child: Text('Mark completed')),
              PopupMenuItem(value: 'failed', child: Text('Mark failed...')),
            ],
          ),
      ]),
    );
  }
}

Future<String?> _askReason(BuildContext context) {
  final ctrl = TextEditingController();
  final form = GlobalKey<FormState>();
  return showDialog<String>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: const Text('Why did it fail?'),
      content: Form(
        key: form,
        child: TextFormField(
          controller: ctrl,
          autofocus: true,
          maxLength: 120,
          decoration: const InputDecoration(labelText: 'Failure reason'),
          validator: (v) => (v?.trim().length ?? 0) < 3 ? 'Enter a short reason.' : null,
        ),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
        FilledButton(
          onPressed: () {
            if (form.currentState!.validate()) Navigator.pop(ctx, ctrl.text.trim());
          },
          child: const Text('Mark failed'),
        ),
      ],
    ),
  );
}

class _CaptureDialog extends StatefulWidget {
  final ApiClient api;
  final Map<String, dynamic> config;
  const _CaptureDialog({required this.api, required this.config});

  @override
  State<_CaptureDialog> createState() => _CaptureDialogState();
}

class _CaptureDialogState extends State<_CaptureDialog> {
  final _form = GlobalKey<FormState>();
  final _reference = TextEditingController();
  final _amount = TextEditingController();
  final _description = TextEditingController();
  final _reason = TextEditingController();
  String? _type;
  String _status = 'pending';
  bool _saving = false;
  // After the first Save attempt, fields re-check themselves as the user edits.
  bool _submitted = false;
  Map<String, String> _serverErrors = {};
  String? _bannerError;

  Map<String, String> get _types => Map<String, String>.from(widget.config['transactionTypes']);
  bool get _monetary => (widget.config['monetaryTypes'] as List).contains(_type);

  @override
  void dispose() {
    for (final c in [_reference, _amount, _description, _reason]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _submit() async {
    setState(() {
      _serverErrors = {};
      _bannerError = null;
    });
    if (!_submitted) setState(() => _submitted = true);
    if (!_form.currentState!.validate()) return;
    setState(() => _saving = true);
    try {
      final res = await widget.api.post('/api/transactions', {
        'reference': _reference.text.trim(),
        'type': _type,
        'status': _status,
        if (_amount.text.trim().isNotEmpty) 'amount': double.parse(_amount.text.trim()),
        'description': _description.text.trim(),
        if (_status == 'failed') 'failureReason': _reason.text.trim(),
      });
      if (mounted) Navigator.pop(context, res);
    } on ApiException catch (e) {
      final duplicate = e.code == 'DUPLICATE_REFERENCE';
      setState(() {
        _saving = false;
        // Week 17 (UAT finding F-02): a reused reference is the clerk's to fix, at the field, with what to check.
        _serverErrors = duplicate
            ? {'reference': 'This reference is already used for a different transaction. '
                'Check the receipt or request number.'}
            : e.fieldErrors;
        _bannerError = e.fieldErrors.isEmpty && !duplicate ? '${e.title}: ${e.message}' : null;
      });
      _form.currentState!.validate();
    }
  }

  String? _server(String field) => _serverErrors[field];

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    return AlertDialog(
      title: const Text('Capture transaction'),
      content: SizedBox(
        width: 460,
        child: Form(
          key: _form,
          autovalidateMode: _submitted ? AutovalidateMode.onUserInteraction : AutovalidateMode.disabled,
          child: SingleChildScrollView(
            child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              if (_bannerError != null)
                Container(
                  margin: const EdgeInsets.only(bottom: 12),
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                      color: t.colorScheme.errorContainer, borderRadius: BorderRadius.circular(8)),
                  child: Text(_bannerError!, style: TextStyle(color: t.colorScheme.onErrorContainer)),
                ),
              TextFormField(
                key: const Key('field-reference'),
                controller: _reference,
                // Week 17 people's UAT (F-22): the duplicate message's advice was cut to one line; allow three.
                decoration: const InputDecoration(
                    labelText: 'Reference number', hintText: 'e.g. OR-2026-00123', helperText: 'Official receipt / request number. Must be unique.',
                    errorMaxLines: 3, helperMaxLines: 2),
                inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[A-Za-z0-9\-]'))],
                validator: (v) {
                  final s = v?.trim() ?? '';
                  if (!RegExp(r'^[A-Za-z0-9][A-Za-z0-9\-]{3,31}$').hasMatch(s)) {
                    return 'Use 4-32 letters, digits or hyphens.';
                  }
                  return _server('reference');
                },
              ),
              const SizedBox(height: 12),
              DropdownButtonFormField<String>(
                key: const Key('field-type'),
                initialValue: _type,
                decoration: const InputDecoration(labelText: 'Transaction type'),
                items: [
                  for (final e in _types.entries)
                    DropdownMenuItem(value: e.key, child: Text('${humanize(e.key)}  (${e.value})')),
                ],
                onChanged: (v) => setState(() => _type = v),
                validator: (v) => v == null ? 'Choose a type.' : _server('type'),
              ),
              const SizedBox(height: 12),
              TextFormField(
                key: const Key('field-amount'),
                controller: _amount,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9.]'))],
                decoration: InputDecoration(
                    labelText: _monetary ? 'Amount (PHP)' : 'Amount (PHP, optional)', prefixText: 'PHP '),
                validator: (v) {
                  final s = v?.trim() ?? '';
                  if (s.isEmpty) return _monetary ? 'Required for this type.' : _server('amount');
                  final n = double.tryParse(s);
                  if (n == null || n < 0 || n > 1000000) return 'Enter 0 to 1,000,000.';
                  return _server('amount');
                },
              ),
              const SizedBox(height: 12),
              DropdownButtonFormField<String>(
                initialValue: _status,
                decoration: const InputDecoration(labelText: 'Status'),
                items: const [
                  DropdownMenuItem(value: 'pending', child: Text('Pending')),
                  DropdownMenuItem(value: 'completed', child: Text('Completed')),
                  DropdownMenuItem(value: 'failed', child: Text('Failed')),
                ],
                onChanged: (v) => setState(() => _status = v!),
              ),
              if (_status == 'failed') ...[
                const SizedBox(height: 12),
                TextFormField(
                  controller: _reason,
                  maxLength: 120,
                  decoration: const InputDecoration(labelText: 'Failure reason'),
                  // Same rule as the server and the status-change dialog: 3 to 120 characters (Week 15, HL-04).
                  validator: (v) {
                    final s = v?.trim() ?? '';
                    if (s.isEmpty) return 'Required when status is failed.';
                    if (s.length < 3) return 'At least 3 characters.';
                    return _server('failureReason');
                  },
                ),
              ],
              const SizedBox(height: 12),
              TextFormField(
                controller: _description,
                maxLength: 200,
                decoration: const InputDecoration(labelText: 'Notes (optional)', helperText: 'Do not enter personal information.'),
              ),
            ]),
          ),
        ),
      ),
      actions: [
        TextButton(onPressed: _saving ? null : () => Navigator.pop(context), child: const Text('Cancel')),
        FilledButton(
          key: const Key('capture-submit'),
          onPressed: _saving ? null : _submit,
          child: _saving
              ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
              : const Text('Save'),
        ),
      ],
    );
  }
}

/// Week 17 (UAT finding F-04): one transaction's audit trail, newest first.
class _HistoryDialog extends StatelessWidget {
  final ApiClient api;
  final Map<String, dynamic> txn;
  const _HistoryDialog({required this.api, required this.txn});

  static String _describe(Map<String, dynamic> a) {
    final what = switch (a['action']) {
      'transaction.captured' => 'Captured as ${a['to']}',
      // Week 17 people's UAT (F-23): "→" is not in the bundled font and showed as a box.
      'transaction.status_changed' => 'Status changed from ${a['from']} to ${a['to']}',
      _ => '${a['action']}',
    };
    return '$what  ·  ${a['actor']} (${a['role']})  ·  ${formatDateTime(a['at'])}';
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: Text('History of ${txn['reference']}'),
      content: SizedBox(
        width: 520,
        child: FutureBuilder<Map<String, dynamic>>(
          future: api.get('/api/audit', {'entityId': '${txn['id']}'}),
          builder: (context, snap) {
            if (snap.hasError) return Text(errorText(snap.error!));
            if (!snap.hasData) return const LinearProgressIndicator();
            final items = (snap.data!['items'] as List).cast<Map<String, dynamic>>();
            if (items.isEmpty) return const Text('No recorded changes.');
            return Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
              for (final a in items) Padding(padding: const EdgeInsets.symmetric(vertical: 4), child: Text(_describe(a))),
            ]);
          },
        ),
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Close'))],
    );
  }
}
