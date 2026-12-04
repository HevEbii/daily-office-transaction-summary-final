import 'package:daily_office_transaction_summary/api/api_client.dart';
import 'package:daily_office_transaction_summary/main.dart';
import 'package:daily_office_transaction_summary/theme/theme_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

const _loginOk = '{"token":"test-token","expiresAt":"2026-11-09T10:00:00.000Z",'
    '"user":{"username":"ana.staff","name":"Ana Reyes","role":"staff"}}';
const _dashboard = '{"businessDate":"2026-10-29","counts":{"total":5,"pending":1,"completed":3,"failed":1},'
    '"latestSummary":null,"openReviewItems":1,'
    '"scheduler":{"cutoff":"17:00","nextCutoffAt":"2026-10-29T17:00:00.000","lastTickAt":null,"nextTickAt":null,"running":[]}}';

http.Response _ok(String body) => http.Response(body, 200, headers: {'content-type': 'application/json'});
http.Response _err(int status, String code, String message) =>
    http.Response('{"error":{"code":"$code","message":"$message"}}', status, headers: {'content-type': 'application/json'});

void main() {
  setUp(() {
    final binding = TestWidgetsFlutterBinding.ensureInitialized();
    binding.platformDispatcher.views.first
      ..physicalSize = const Size(1400, 1100)
      ..devicePixelRatio = 1.0;
  });
  tearDown(() {
    final binding = TestWidgetsFlutterBinding.ensureInitialized();
    binding.platformDispatcher.views.first
      ..resetPhysicalSize()
      ..resetDevicePixelRatio();
  });

  Future<void> signIn(WidgetTester tester) async {
    await tester.enterText(find.byKey(const Key('signin-username')), 'ana.staff');
    await tester.enterText(find.byKey(const Key('signin-password')), 'a-fictional-password');
    await tester.tap(find.byKey(const Key('signin-submit')));
  }

  testWidgets('starts in Light Corporate and the button switches to Dark Corporate', (tester) async {
    final controller = ThemeController();
    await tester.pumpWidget(DotsApp(api: ApiClient(), themeController: controller));

    MaterialApp app() => tester.widget<MaterialApp>(find.byType(MaterialApp));
    expect(app().themeMode, ThemeMode.light);
    expect(find.byTooltip('Switch to Dark Corporate'), findsOneWidget);

    await tester.tap(find.byKey(const Key('theme-toggle')));
    await tester.pump();
    expect(app().themeMode, ThemeMode.dark);
    expect(find.byTooltip('Switch to Light Corporate'), findsOneWidget);
  });

  testWidgets('V-01 empty sign-in shows field errors and sends no request', (tester) async {
    var calls = 0;
    final api = ApiClient(client: MockClient((_) async {
      calls++;
      return _ok('{}');
    }));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await tester.tap(find.byKey(const Key('signin-submit')));
    await tester.pump();
    expect(find.text('Enter your username.'), findsOneWidget);
    expect(find.text('Enter your password.'), findsOneWidget);
    expect(calls, 0);
  });

  testWidgets('V-02 wrong password shows a generic error and clears the password', (tester) async {
    final api = ApiClient(client: MockClient((_) async => _err(401, 'INVALID_CREDENTIALS', 'Incorrect username or password.')));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await signIn(tester);
    await tester.pumpAndSettle();
    expect(find.text('Sign-in failed'), findsOneWidget);
    expect(find.text('Incorrect username or password.'), findsOneWidget);
    expect(api.identity, isNull);
    final password = tester.widget<TextFormField>(find.byKey(const Key('signin-password')));
    expect(password.controller!.text, isEmpty);
    // Focus returns to the password field, so a keyboard user can type again.
    expect(FocusManager.instance.primaryFocus?.hasPrimaryFocus, isTrue);
    await tester.enterText(find.byKey(const Key('signin-password')), 'second-try-value');
    expect(tester.widget<TextFormField>(find.byKey(const Key('signin-password'))).controller!.text, 'second-try-value');
  });

  testWidgets('V-03 a locked account says to wait and gets no session', (tester) async {
    final api = ApiClient(client: MockClient((_) async =>
        _err(429, 'TOO_MANY_ATTEMPTS', 'Too many failed attempts. Wait 15 minutes, then try again.')));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await signIn(tester);
    await tester.pumpAndSettle();
    expect(find.text('Too many attempts'), findsOneWidget);
    expect(find.textContaining('Wait 15 minutes'), findsOneWidget);
    expect(api.identity, isNull);
  });

  testWidgets('V-04 an expired session returns to sign-in and says why', (tester) async {
    final api = ApiClient(client: MockClient((req) async => req.url.path == '/api/auth/login'
        ? _ok(_loginOk)
        : _err(401, 'SESSION_EXPIRED', 'Your session has expired. Please sign in again.')));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await signIn(tester);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('signin-submit')), findsOneWidget);
    expect(find.text('Your session has expired. Please sign in again.'), findsOneWidget);
    expect(api.identity, isNull);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('V-05 a 403 shows "Not allowed for your role" and keeps the session', (tester) async {
    final api = ApiClient(client: MockClient((req) async => req.url.path == '/api/auth/login'
        ? _ok(_loginOk)
        : _err(403, 'FORBIDDEN', 'The staff role cannot perform this action.')));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await signIn(tester);
    await tester.pump();
    await tester.pump();
    await tester.pump();
    expect(find.text('Not allowed for your role'), findsOneWidget);
    expect(api.identity, isNotNull);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('V-06 network failure at sign-in shows the network state', (tester) async {
    final api = ApiClient(client: MockClient((_) async => throw http.ClientException('down')));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await signIn(tester);
    await tester.pumpAndSettle();
    expect(find.text('Cannot reach the server'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('network failure after sign-in shows an error state with retry', (tester) async {
    final api = ApiClient(client: MockClient((req) async {
      if (req.url.path == '/api/auth/login') return _ok(_loginOk);
      throw http.ClientException('down');
    }));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await signIn(tester);
    await tester.pump();
    await tester.pump();
    await tester.pump();
    expect(find.text('Cannot reach the server'), findsOneWidget);
    expect(find.text('Try again'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('dashboard renders counts, and calls carry the token but no role claim', (tester) async {
    final seen = <http.BaseRequest>[];
    final api = ApiClient(client: MockClient((req) async {
      seen.add(req);
      return req.url.path == '/api/auth/login' ? _ok(_loginOk) : _ok(_dashboard);
    }));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await signIn(tester);
    await tester.pump();
    await tester.pump();
    await tester.pump();
    expect(find.text('Today at a glance'), findsOneWidget);
    expect(find.text('5'), findsOneWidget);
    expect(find.textContaining('failure needs a human decision'), findsOneWidget);

    final call = seen.firstWhere((r) => r.url.path == '/api/dashboard');
    expect(call.headers['authorization'], 'Bearer test-token');
    expect(call.headers.containsKey('x-role'), isFalse);
    expect(call.headers.containsKey('x-actor'), isFalse);
    // Dispose the dashboard so its auto-refresh timer is cancelled.
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('sign-out ends the session on the server and returns to sign-in', (tester) async {
    final paths = <String>[];
    final api = ApiClient(client: MockClient((req) async {
      paths.add(req.url.path);
      return req.url.path == '/api/auth/login' ? _ok(_loginOk) : _ok(_dashboard);
    }));
    await tester.pumpWidget(DotsApp(api: api, themeController: ThemeController()));
    await signIn(tester);
    await tester.pump();
    await tester.pump();
    await tester.pump();
    await tester.tap(find.byIcon(Icons.logout));
    await tester.pump();
    await tester.pump();
    await tester.pump();
    expect(paths, contains('/api/auth/logout'));
    expect(api.identity, isNull);
    expect(find.byKey(const Key('signin-submit')), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });
}
