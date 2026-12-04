import 'dart:async';
import 'dart:convert';

import 'package:daily_office_transaction_summary/api/api_client.dart';
import 'package:daily_office_transaction_summary/screens/shell.dart';
import 'package:daily_office_transaction_summary/screens/transactions_screen.dart';
import 'package:daily_office_transaction_summary/theme/app_theme.dart';
import 'package:daily_office_transaction_summary/theme/theme_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Week 15 Flutter state tests. Test names carry the IDs in
/// docs/week15/TRACEABILITY_MATRIX.md; results are in docs/week15/TEST_RECORD.md.
/// All data is fictional and the HTTP client is a fake: no network is used.

const _config = {
  'cutoff': '17:00',
  'transactionTypes': {'payment': 'Cashiering', 'refund': 'Cashiering', 'inquiry': 'Front Desk'},
  'monetaryTypes': ['payment', 'refund'],
};
const _dashboard = {
  'businessDate': '2026-11-10',
  'counts': {'total': 0, 'pending': 0, 'completed': 0, 'failed': 0},
  'latestSummary': null,
  'openReviewItems': 0,
  'scheduler': {'cutoff': '17:00', 'nextCutoffAt': '2026-11-10T17:00:00.000', 'lastTickAt': null, 'nextTickAt': null, 'running': []},
};
const _txn = {
  'id': 'TXN-1', 'reference': 'W15-UI-0001', 'type': 'inquiry', 'category': 'Front Desk', 'status': 'pending',
  'amount': null, 'description': '', 'capturedAt': '2026-11-10T09:00:00.000', 'businessDate': '2026-11-10',
  'capturedBy': 'Ana Fictional', 'updatedAt': '2026-11-10T09:00:00.000', 'failureReason': null,
};
const _summary = {
  'id': 'SUM-1', 'businessDate': '2026-11-09', 'version': 1, 'status': 'delivered',
  'totals': {'total': 2, 'completed': 1, 'pending': 0, 'failed': 1},
  'byCategory': {
    'Front Desk': {'completed': 1, 'pending': 0, 'failed': 1, 'amount': 0},
  },
  'amountCompleted': 0,
  'exceptions': [
    {'kind': 'failed_transaction', 'transactionId': 'TXN-2', 'reference': 'W15-UI-0002', 'category': 'Front Desk', 'detail': 'Client lacked a document'},
  ],
  'generatedAt': '2026-11-09T17:00:05.000', 'generatedBy': 'scheduler', 'deliveredAt': '2026-11-09T17:00:06.000',
  'deliveryId': 'MSG-1', 'acknowledgedBy': null, 'acknowledgedAt': null, 'acknowledgementNote': null,
};

http.Response _json(Object body, [int status = 200, Map<String, String> headers = const {}]) =>
    http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json', ...headers});
http.Response _err(int status, String code, String message, {Map<String, String>? fields, Map<String, String> headers = const {}}) =>
    _json({'error': {'code': code, 'message': message, if (fields != null) 'details': {'fields': fields}}}, status, headers);

/// A client already signed in with [role]. [route] answers every other call.
Future<ApiClient> _signedIn(String role, Future<http.Response> Function(http.Request req) route,
    {Duration timeout = const Duration(seconds: 10)}) async {
  final api = ApiClient(
    timeout: timeout,
    client: MockClient((req) async => req.url.path == '/api/auth/login'
        ? _json({'token': 't', 'expiresAt': '2026-11-10T10:00:00.000Z', 'user': {'username': 'u', 'name': 'Ana Fictional', 'role': role}})
        : route(req)),
  );
  await api.login('u', 'a-fictional-password');
  return api;
}

/// The usual answers for the transactions screen; [transactions] decides the list.
Future<http.Response> Function(http.Request) _txnRoutes(FutureOr<http.Response> Function(http.Request) transactions) =>
    (req) async => switch (req.url.path) {
          '/api/config' => _json(_config),
          '/api/dashboard' => _json(_dashboard),
          '/api/transactions' => await transactions(req),
          _ => _err(404, 'NOT_FOUND', 'No route.'),
        };

/// Hosts a screen with the app's own theme and theme scope, as main.dart does.
Widget _host(Widget child) => ThemeScope(
      controller: ThemeController(),
      child: MaterialApp(theme: AppTheme.lightCorporate(), home: Scaffold(body: child)),
    );

void main() {
  void setSize(WidgetTester tester, Size size) {
    tester.view
      ..physicalSize = size
      ..devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
  }

  Future<void> openCapture(WidgetTester tester) async {
    await tester.tap(find.byKey(const Key('capture-button')));
    await tester.pumpAndSettle();
  }

  Future<void> chooseType(WidgetTester tester, String label) async {
    await tester.tap(find.byKey(const Key('field-type')));
    await tester.pumpAndSettle();
    await tester.tap(find.text(label).last);
    await tester.pumpAndSettle();
  }

  testWidgets('W-01 transactions show a loading state, then the empty state', (tester) async {
    setSize(tester, const Size(1400, 1000));
    final pending = Completer<http.Response>();
    final api = await _signedIn('staff', _txnRoutes((_) => pending.future));
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pump();
    expect(find.text('Loading transactions...'), findsOneWidget);
    expect(find.byType(CircularProgressIndicator), findsWidgets);

    pending.complete(_json({'items': [], 'count': 0}));
    await tester.pumpAndSettle();
    expect(find.text('No transactions'), findsOneWidget);
    expect(find.text('Nothing has been captured for this period yet.'), findsOneWidget);
  });

  testWidgets('W-02 a successful capture shows a success message and the new row', (tester) async {
    setSize(tester, const Size(1400, 1000));
    var stored = <Object>[];
    final api = await _signedIn('staff', _txnRoutes((req) {
      if (req.method == 'POST') {
        stored = [_txn];
        return _json({..._txn, 'replayed': false}, 201);
      }
      return _json({'items': stored, 'count': stored.length});
    }));
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    await openCapture(tester);
    await tester.enterText(find.byKey(const Key('field-reference')), 'W15-UI-0001');
    await chooseType(tester, 'Inquiry  (Front Desk)');
    await tester.tap(find.byKey(const Key('capture-submit')));
    await tester.pumpAndSettle();
    expect(find.text('Captured W15-UI-0001 (Front Desk).'), findsOneWidget);
    expect(find.text('W15-UI-0001'), findsOneWidget);
  });

  testWidgets('W-03 a 422 field error from the server appears under that field', (tester) async {
    setSize(tester, const Size(1400, 1000));
    final api = await _signedIn('staff', _txnRoutes((req) => req.method == 'POST'
        ? _err(422, 'VALIDATION_FAILED', 'Some fields are invalid.', fields: {'type': 'Must be one of: payment, refund, inquiry.'})
        : _json({'items': [], 'count': 0})));
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    await openCapture(tester);
    await tester.enterText(find.byKey(const Key('field-reference')), 'W15-UI-0003');
    await chooseType(tester, 'Inquiry  (Front Desk)');
    await tester.tap(find.byKey(const Key('capture-submit')));
    await tester.pumpAndSettle();
    expect(find.text('Must be one of: payment, refund, inquiry.'), findsOneWidget);
    expect(find.text('Capture transaction'), findsWidgets, reason: 'the dialog stays open');
  });

  testWidgets('W-04 a 409 duplicate shows the conflict at the reference field (changed in Week 17, F-02)', (tester) async {
    setSize(tester, const Size(1400, 1000));
    final api = await _signedIn('staff', _txnRoutes((req) => req.method == 'POST'
        ? _err(409, 'DUPLICATE_REFERENCE', 'Reference W15-UI-0004 was already captured with different details.')
        : _json({'items': [], 'count': 0})));
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    await openCapture(tester);
    await tester.enterText(find.byKey(const Key('field-reference')), 'W15-UI-0004');
    await chooseType(tester, 'Inquiry  (Front Desk)');
    await tester.tap(find.byKey(const Key('capture-submit')));
    await tester.pumpAndSettle();
    // Week 17 (UAT finding F-02): the duplicate is now shown at the reference field, with what to check, instead of
    // the banner "Action not possible right now: ..." that this test asserted in Weeks 15-16.
    expect(find.text('This reference is already used for a different transaction. Check the receipt or request number.'), findsOneWidget);
  });

  testWidgets('W-05 a 404 shows the not-found state without crashing', (tester) async {
    setSize(tester, const Size(1400, 1000));
    final api = await _signedIn('staff', _txnRoutes((_) => _err(404, 'NOT_FOUND', 'Not found.')));
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    expect(find.text('Not found'), findsOneWidget);
    expect(find.text('Try again'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('W-06 a 500 shows "Server error" with the reference and no raw body', (tester) async {
    setSize(tester, const Size(1400, 1000));
    final api = await _signedIn('staff', _txnRoutes((_) => _err(500, 'INTERNAL', 'Unexpected server error. Reference: REQ-w15-0006',
        headers: {'x-request-id': 'REQ-w15-0006'})));
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    expect(find.text('Server error'), findsOneWidget);
    expect(find.text('Reference: REQ-w15-0006'), findsOneWidget);
    expect(find.textContaining('"error"'), findsNothing);
    expect(find.textContaining('INTERNAL'), findsNothing);
  });

  testWidgets('W-07 no answer within the 10 s client timeout shows the network state', (tester) async {
    setSize(tester, const Size(1400, 1000));
    final api = await _signedIn('staff', _txnRoutes((_) async {
      await Future<void>.delayed(const Duration(seconds: 11));
      return _json({'items': [], 'count': 0});
    }));
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pump();
    expect(find.text('Loading transactions...'), findsOneWidget);
    await tester.pump(const Duration(seconds: 10, milliseconds: 100));
    await tester.pump();
    expect(find.text('Cannot reach the server'), findsOneWidget);
    expect(find.textContaining('did not answer in time'), findsOneWidget);
    expect(find.text('Try again'), findsOneWidget);
    await tester.pump(const Duration(seconds: 2)); // let the slow fake answer finish
  });

  testWidgets('W-08 staff do not see Logs in the navigation; a supervisor does', (tester) async {
    setSize(tester, const Size(1400, 1000));
    Future<http.Response> routes(http.Request req) async => _json(_dashboard);
    for (final (role, logs) in [('staff', findsNothing), ('supervisor', findsOneWidget)]) {
      final api = await _signedIn(role, routes);
      await tester.pumpWidget(_host(AppShell(api: api, onSignOut: () {})));
      await tester.pump();
      expect(find.text('Logs'), logs, reason: role);
      expect(find.text('Transactions'), findsOneWidget);
      await tester.pumpWidget(const SizedBox()); // stop the dashboard refresh timer
    }
  });

  testWidgets('W-09 dashboard, transactions and summaries fit at 390 x 844 and 768 x 1024', (tester) async {
    final api = await _signedIn('supervisor', (req) async => switch (req.url.path) {
          '/api/config' => _json(_config),
          '/api/dashboard' => _json(_dashboard),
          '/api/transactions' => _json({'items': [_txn], 'count': 1}),
          '/api/summaries' => _json({'items': [_summary]}),
          _ => _err(404, 'NOT_FOUND', 'No route.'),
        });
    for (final size in const [Size(390, 844), Size(768, 1024)]) {
      setSize(tester, size);
      await tester.pumpWidget(_host(AppShell(api: api, onSignOut: () {})));
      await tester.pump();
      expect(find.byType(NavigationBar), findsOneWidget, reason: 'compact navigation at ${size.width}');
      expect(find.byType(NavigationRail), findsNothing);
      expect(tester.takeException(), isNull, reason: 'no overflow on the dashboard at ${size.width}');
      await tester.tap(find.descendant(of: find.byType(NavigationBar), matching: find.byIcon(Icons.receipt_long_outlined)));
      await tester.pump();
      await tester.pump();
      expect(find.text('W15-UI-0001'), findsOneWidget, reason: 'transactions at ${size.width}');
      expect(tester.takeException(), isNull, reason: 'no overflow on transactions at ${size.width}');
      await tester.tap(find.descendant(of: find.byType(NavigationBar), matching: find.byIcon(Icons.summarize_outlined)));
      await tester.pump();
      await tester.pump();
      expect(find.text('2026-11-09'), findsWidgets, reason: 'summaries at ${size.width}');
      expect(tester.takeException(), isNull, reason: 'no overflow on summaries at ${size.width}');
      await tester.pumpWidget(const SizedBox());
    }
  });

  testWidgets('W-10 the form refuses values past its limits and sends nothing', (tester) async {
    setSize(tester, const Size(1400, 1000));
    var posts = 0;
    final api = await _signedIn('staff', _txnRoutes((req) {
      if (req.method == 'POST') posts++;
      return _json({'items': [], 'count': 0});
    }));
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    await openCapture(tester);
    await tester.enterText(find.byKey(const Key('field-reference')), 'W15-${'C' * 29}'); // 33 characters
    await chooseType(tester, 'Refund  (Cashiering)');
    await tester.enterText(find.byKey(const Key('field-amount')), '1000000.01');
    await tester.tap(find.byType(DropdownButtonFormField<String>).last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Failed').last);
    await tester.pumpAndSettle();
    await tester.enterText(find.widgetWithText(TextFormField, 'Failure reason'), 'ab');
    final notes = find.widgetWithText(TextFormField, 'Notes (optional)');
    await tester.enterText(notes, 'n' * 201);
    await tester.tap(find.byKey(const Key('capture-submit')));
    await tester.pumpAndSettle();

    expect(find.text('Use 4-32 letters, digits or hyphens.'), findsOneWidget);
    expect(find.text('Enter 0 to 1,000,000.'), findsOneWidget);
    expect(find.text('At least 3 characters.'), findsOneWidget);
    expect(tester.widget<TextFormField>(notes).controller!.text.length, 200, reason: 'notes are cut at 200 characters');
    expect(posts, 0, reason: 'nothing is sent while the form has errors');
  });
}
