import 'dart:convert';

import 'package:daily_office_transaction_summary/api/api_client.dart';
import 'dart:async';

import 'package:daily_office_transaction_summary/screens/automation_screen.dart';
import 'package:daily_office_transaction_summary/screens/sign_in_screen.dart';
import 'package:daily_office_transaction_summary/screens/summaries_screen.dart';
import 'package:daily_office_transaction_summary/screens/transactions_screen.dart';
import 'package:daily_office_transaction_summary/theme/app_theme.dart';
import 'package:daily_office_transaction_summary/theme/theme_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Week 17 tests for the UAT findings fixed this week (docs/week17/FINDINGS.md). Each was run and failed
/// before its fix. All data is fictional and the HTTP client is a fake: no network is used.

const _config = {
  'cutoff': '17:00',
  'transactionTypes': {'payment': 'Cashiering', 'inquiry': 'Front Desk'},
  'monetaryTypes': ['payment'],
};
const _txn = {
  'id': 'TXN-17', 'reference': 'UAT-S1-02', 'type': 'inquiry', 'category': 'Front Desk', 'status': 'completed',
  'amount': null, 'description': '', 'capturedAt': '2026-11-18T09:00:00.000', 'businessDate': '2026-11-18',
  'capturedBy': 'UAT Staff', 'updatedAt': '2026-11-18T09:05:00.000', 'failureReason': null,
};

http.Response _json(Object body, [int status = 200]) =>
    http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json'});
http.Response _err(int status, String code, String message) =>
    _json({'error': {'code': code, 'message': message}}, status);

Future<ApiClient> _signedIn(String role, Future<http.Response> Function(http.Request req) route) async {
  final api = ApiClient(
    client: MockClient((req) async => req.url.path == '/api/auth/login'
        ? _json({'token': 't', 'expiresAt': '2026-11-18T10:00:00.000Z', 'user': {'username': 'u', 'name': 'UAT Person', 'role': role}})
        : route(req)),
  );
  await api.login('u', 'a-fictional-password');
  return api;
}

Widget _host(Widget child) => ThemeScope(
      controller: ThemeController(),
      child: MaterialApp(theme: AppTheme.lightCorporate(), home: Scaffold(body: child)),
    );

void main() {
  void setSize(WidgetTester tester) {
    tester.view
      ..physicalSize = const Size(1400, 1000)
      ..devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
  }

  testWidgets('W17-01 (F-02) a reused reference is shown at the reference field, not as a temporary problem', (tester) async {
    setSize(tester);
    final api = await _signedIn('staff', (req) async => switch (req.url.path) {
          '/api/config' => _json(_config),
          '/api/transactions' => req.method == 'POST'
              ? _err(409, 'DUPLICATE_REFERENCE', 'Reference UAT-S1-01 was already captured with different details.')
              : _json({'items': [], 'count': 0}),
          _ => _err(404, 'NOT_FOUND', 'No route.'),
        });
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('capture-button')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('field-reference')), 'UAT-S1-01');
    await tester.tap(find.byKey(const Key('field-type')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Inquiry  (Front Desk)').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('capture-submit')));
    await tester.pumpAndSettle();
    expect(find.textContaining('right now'), findsNothing);
    expect(find.textContaining('already used for a different transaction'), findsOneWidget);
    expect(find.textContaining('Check the receipt or request number'), findsOneWidget);
  });

  testWidgets('W17-02 (F-03) a summary whose delivery failed says it can be retried, not that it failed permanently', (tester) async {
    setSize(tester);
    final failed = {
      'id': 'SUM-17', 'businessDate': '2026-11-17', 'version': 1, 'status': 'delivery_failed',
      'totals': {'total': 1, 'completed': 1, 'pending': 0, 'failed': 0},
      'byCategory': {'Front Desk': {'completed': 1, 'pending': 0, 'failed': 0, 'amount': 0}},
      'amountCompleted': 0, 'exceptions': [], 'generatedAt': '2026-11-17T17:00:05.000', 'generatedBy': 'scheduler',
      'deliveredAt': null, 'deliveryId': null, 'acknowledgedBy': null, 'acknowledgedAt': null, 'acknowledgementNote': null,
    };
    final api = await _signedIn('supervisor', (req) async => req.url.path == '/api/summaries'
        ? _json({'items': [failed]})
        : _err(404, 'NOT_FOUND', 'No route.'));
    await tester.pumpWidget(_host(SummariesScreen(api: api)));
    await tester.pumpAndSettle();
    expect(find.textContaining('permanently'), findsNothing);
    expect(find.textContaining('Fix confirmed - retry'), findsOneWidget);
  });

  testWidgets('W17-03 (F-04) a supervisor can open a transaction\'s history and see who changed its status', (tester) async {
    setSize(tester);
    final api = await _signedIn('supervisor', (req) async => switch (req.url.path) {
          '/api/config' => _json(_config),
          '/api/dashboard' => _json({'businessDate': '2026-11-18', 'counts': {'total': 1, 'pending': 0, 'completed': 1, 'failed': 0},
              'latestSummary': null, 'openReviewItems': 0, 'scheduler': {}}),
          '/api/transactions' => _json({'items': [_txn], 'count': 1}),
          '/api/audit' => req.url.queryParameters['entityId'] == 'TXN-17'
              ? _json({'items': [
                  {'id': 2, 'at': '2026-11-18T09:05:00+08:00', 'actor': 'UAT Staff', 'role': 'staff', 'action': 'transaction.status_changed',
                   'entity': 'transaction', 'entityId': 'TXN-17', 'from': 'pending', 'to': 'completed', 'correlationId': 'REQ-1'},
                  {'id': 1, 'at': '2026-11-18T09:00:00+08:00', 'actor': 'UAT Staff', 'role': 'staff', 'action': 'transaction.captured',
                   'entity': 'transaction', 'entityId': 'TXN-17', 'from': null, 'to': 'pending', 'correlationId': 'REQ-0'},
                ]})
              : _err(422, 'VALIDATION_FAILED', 'entityId is required here.'),
          _ => _err(404, 'NOT_FOUND', 'No route.'),
        });
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('history-TXN-17')));
    await tester.pumpAndSettle();
    // Week 17 people's UAT (F-23): the arrow "→" is not in the bundled font and showed as a box; words instead.
    expect(find.textContaining('changed from pending to completed'), findsOneWidget);
    expect(find.textContaining('→'), findsNothing);
    expect(find.textContaining('UAT Staff (staff)'), findsNWidgets(2));
  });

  testWidgets('W17-03b (F-04) staff do not get the history button', (tester) async {
    setSize(tester);
    final api = await _signedIn('staff', (req) async => switch (req.url.path) {
          '/api/config' => _json(_config),
          '/api/dashboard' => _json({'businessDate': '2026-11-18', 'counts': {'total': 1, 'pending': 0, 'completed': 1, 'failed': 0},
              'latestSummary': null, 'openReviewItems': 0, 'scheduler': {}}),
          '/api/transactions' => _json({'items': [_txn], 'count': 1}),
          _ => _err(404, 'NOT_FOUND', 'No route.'),
        });
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    expect(find.text('UAT-S1-02'), findsOneWidget, reason: 'the list is shown, so the missing button means something');
    expect(find.byKey(const Key('history-TXN-17')), findsNothing);
  });

  testWidgets('W17-04 (F-05) the Automation page warns when background work is not progressing', (tester) async {
    setSize(tester);
    final api = await _signedIn('admin', (req) async => switch (req.url.path) {
          '/api/jobs' => _json({'items': []}),
          '/api/review-items' => _json({'items': []}),
          '/api/health/workers' => _json({'status': 'degraded', 'queue': 'stalled', 'scheduler': 'ok', 'time': '2026-11-18T10:00:00+08:00'}, 503),
          _ => _err(404, 'NOT_FOUND', 'No route.'),
        });
    await tester.pumpWidget(_host(AutomationScreen(api: api)));
    await tester.pump(const Duration(milliseconds: 500));
    expect(find.textContaining('Background work is not progressing'), findsOneWidget);
    expect(find.textContaining('queue worker'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('W17-05 (F-22) the duplicate-reference message is not cut to one line', (tester) async {
    setSize(tester);
    final api = await _signedIn('staff', (req) async => switch (req.url.path) {
          '/api/config' => _json(_config),
          '/api/transactions' => _json({'items': [], 'count': 0}),
          _ => _err(404, 'NOT_FOUND', 'No route.'),
        });
    await tester.pumpWidget(_host(TransactionsScreen(api: api)));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('capture-button')));
    await tester.pumpAndSettle();
    final field = tester.widget<TextField>(
        find.descendant(of: find.byKey(const Key('field-reference')), matching: find.byType(TextField)));
    expect(field.decoration!.errorMaxLines ?? 1, greaterThanOrEqualTo(3));
  });

  testWidgets('W17-06 (F-21) the password field stays editable while signing in and after a wrong password', (tester) async {
    setSize(tester);
    final answer = Completer<http.Response>();
    final api = ApiClient(client: MockClient((req) => answer.future));
    await tester.pumpWidget(_host(SignInScreen(api: api, onSignedIn: () {})));
    await tester.enterText(find.byKey(const Key('signin-username')), 'uat.staff');
    await tester.enterText(find.byKey(const Key('signin-password')), 'wrong-password');
    await tester.testTextInput.receiveAction(TextInputAction.done); // Enter inside the password field
    await tester.pump();
    EditableText password() => tester.widget<EditableText>(
        find.descendant(of: find.byKey(const Key('signin-password')), matching: find.byType(EditableText)));
    expect(password().readOnly, isFalse, reason: 'toggling read-only on a focused field is what lost the typing on the web');
    answer.complete(_err(401, 'INVALID_CREDENTIALS', 'Incorrect username or password.'));
    await tester.pumpAndSettle();
    expect(find.text('Incorrect username or password.'), findsOneWidget);
    expect(password().focusNode.hasFocus, isTrue);
    await tester.enterText(find.byKey(const Key('signin-password')), 'typed-again');
    expect(password().controller.text, 'typed-again');
  });
}
