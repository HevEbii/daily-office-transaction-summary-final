import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

/// Base URL of the backend. Override at build time:
/// flutter run -d chrome --web-port=5000 --dart-define=API_BASE=https://localhost:8443
const apiBase = String.fromEnvironment('API_BASE', defaultValue: 'https://localhost:8443');

/// What kind of failure happened, so screens can show the right state.
enum ApiErrorKind { network, unauthenticated, forbidden, notFound, validation, conflict, rateLimited, server }

class ApiException implements Exception {
  final ApiErrorKind kind;
  final int? status;
  final String code;
  final String message;
  final Map<String, String> fieldErrors;
  final String? requestId;

  const ApiException(this.kind, this.code, this.message,
      {this.status, this.fieldErrors = const {}, this.requestId});

  String get title => switch (kind) {
        ApiErrorKind.network => 'Cannot reach the server',
        ApiErrorKind.unauthenticated => code == 'INVALID_CREDENTIALS' ? 'Sign-in failed' : 'Sign-in required',
        ApiErrorKind.forbidden => 'Not allowed for your role',
        ApiErrorKind.notFound => 'Not found',
        ApiErrorKind.validation => 'Please check the form',
        ApiErrorKind.conflict => 'Action not possible',   // Week 17 (F-02): "right now" read as a temporary fault
        ApiErrorKind.rateLimited => 'Too many attempts',
        ApiErrorKind.server => 'Server error',
      };

  @override
  String toString() => message;
}

/// The signed-in user, as told by the server. The token is held only here, in
/// memory (DR-09); a page refresh means signing in again. The role decides which
/// buttons appear, but the server makes the real decision on every call.
class Identity {
  final String name;
  final String role;
  final String token;
  const Identity(this.name, this.role, this.token);

  bool get canCapture => role == 'staff' || role == 'admin';
  bool get canAcknowledge => role == 'supervisor' || role == 'admin';
  bool get canRunJobs => role == 'supervisor' || role == 'admin';
  bool get isAdmin => role == 'admin';
  /// Week 17 (F-04): the audit trail is for supervisors and administrators (the server enforces it).
  bool get canViewAudit => role == 'supervisor' || role == 'admin';
}

class ApiClient {
  final http.Client _http;
  final String baseUrl;
  final Duration timeout;
  Identity? identity;

  /// Called when the server refuses the session, with its reason.
  void Function(ApiException)? onUnauthenticated;

  ApiClient({http.Client? client, this.baseUrl = apiBase, this.timeout = const Duration(seconds: 10)})
      : _http = client ?? http.Client();

  Future<void> login(String username, String password) async {
    final j = await _send('POST', '/api/auth/login', body: {'username': username, 'password': password});
    final user = (j['user'] as Map).cast<String, dynamic>();
    identity = Identity(user['name'] as String, user['role'] as String, j['token'] as String);
  }

  /// Ends the session on the server. The local copy is cleared even if the
  /// server cannot be reached; the token then simply expires.
  Future<void> logout() async {
    if (identity == null) return;
    try {
      await _send('POST', '/api/auth/logout');
    } on ApiException {
      // Nothing more to do.
    } finally {
      identity = null;
    }
  }

  /// Week 17 (F-05): the public background-work signal answers 503 with a JSON body when work is stalled,
  /// so it is read here without turning that answer into an error. Null when it cannot be read at all.
  Future<Map<String, dynamic>?> workersStatus() async {
    try {
      final res = await _http.get(Uri.parse('$baseUrl/api/health/workers')).timeout(timeout);
      final decoded = jsonDecode(res.body);
      return decoded is Map<String, dynamic> ? decoded : null;
    } catch (_) {
      return null;
    }
  }

  Future<Map<String, dynamic>> get(String path, [Map<String, String>? query]) =>
      _send('GET', path, query: query);
  Future<Map<String, dynamic>> post(String path, [Object? body]) => _send('POST', path, body: body);
  Future<Map<String, dynamic>> put(String path, Object body) => _send('PUT', path, body: body);
  Future<Map<String, dynamic>> patch(String path, Object body) => _send('PATCH', path, body: body);

  Future<Map<String, dynamic>> _send(String method, String path,
      {Map<String, String>? query, Object? body}) async {
    final uri = Uri.parse('$baseUrl$path').replace(
        queryParameters: query == null || query.isEmpty ? null : query);
    final req = http.Request(method, uri)
      ..headers.addAll({
        'content-type': 'application/json',
        if (identity != null) 'authorization': 'Bearer ${identity!.token}',
      });
    if (body != null) req.body = jsonEncode(body);

    http.Response res;
    try {
      res = await http.Response.fromStream(await _http.send(req).timeout(timeout));
    } on TimeoutException {
      throw const ApiException(ApiErrorKind.network, 'TIMEOUT',
          'The server did not answer in time. Check that the backend is running, then try again.');
    } catch (_) {
      throw ApiException(ApiErrorKind.network, 'NETWORK',
          'Could not connect to $baseUrl. Check that the backend is running and that this browser trusts its certificate, then try again.');
    }

    Map<String, dynamic> json = const {};
    if (res.body.isNotEmpty) {
      try {
        final decoded = jsonDecode(res.body);
        if (decoded is Map<String, dynamic>) json = decoded;
      } on FormatException {
        // Non-JSON body (e.g. a proxy error page) is handled below.
      }
    }
    if (res.statusCode >= 200 && res.statusCode < 300) return json;

    final err = (json['error'] as Map?)?.cast<String, dynamic>() ?? const {};
    final details = (err['details'] as Map?)?.cast<String, dynamic>() ?? const {};
    final fields = (details['fields'] as Map?)?.map((k, v) => MapEntry('$k', '$v')) ?? const {};
    final kind = switch (res.statusCode) {
      401 => ApiErrorKind.unauthenticated,
      403 => ApiErrorKind.forbidden,
      404 => ApiErrorKind.notFound,
      400 || 413 || 422 => ApiErrorKind.validation,
      409 => ApiErrorKind.conflict,
      429 => ApiErrorKind.rateLimited,
      _ => ApiErrorKind.server,
    };
    final failure = ApiException(
      kind,
      (err['code'] as String?) ?? 'HTTP_${res.statusCode}',
      (err['message'] as String?) ?? 'The server returned ${res.statusCode}.',
      status: res.statusCode,
      fieldErrors: Map<String, String>.from(fields),
      requestId: res.headers['x-request-id'],
    );
    if (kind == ApiErrorKind.unauthenticated) onUnauthenticated?.call(failure);
    throw failure;
  }
}
