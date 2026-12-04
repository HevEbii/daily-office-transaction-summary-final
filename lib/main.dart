import 'package:flutter/material.dart';

import 'api/api_client.dart';
import 'screens/shell.dart';
import 'screens/sign_in_screen.dart';
import 'theme/app_theme.dart';
import 'theme/theme_controller.dart';

void main() {
  runApp(DotsApp(api: ApiClient(), themeController: ThemeController()));
}

/// Daily Office Transaction Summary (Project 22).
class DotsApp extends StatefulWidget {
  final ApiClient api;
  final ThemeController themeController;
  const DotsApp({super.key, required this.api, required this.themeController});

  @override
  State<DotsApp> createState() => _DotsAppState();
}

class _DotsAppState extends State<DotsApp> {
  ApiException? _signOutReason;

  @override
  void initState() {
    super.initState();
    widget.api.onUnauthenticated = (failure) {
      // A failed sign-in has no session yet; the sign-in screen shows that error.
      if (widget.api.identity == null) return;
      setState(() {
        widget.api.identity = null;
        _signOutReason = failure;
      });
    };
  }

  Future<void> _signOut() async {
    await widget.api.logout();
    if (mounted) setState(() => _signOutReason = null);
  }

  @override
  Widget build(BuildContext context) {
    return ThemeScope(
      controller: widget.themeController,
      child: ValueListenableBuilder<ThemeMode>(
        valueListenable: widget.themeController,
        builder: (context, mode, _) => MaterialApp(
          title: 'Daily Office Transaction Summary',
          debugShowCheckedModeBanner: false,
          theme: AppTheme.lightCorporate(),
          darkTheme: AppTheme.darkCorporate(),
          themeMode: mode,
          home: widget.api.identity == null
              ? SignInScreen(
                  api: widget.api,
                  notice: _signOutReason,
                  onSignedIn: () => setState(() => _signOutReason = null),
                )
              : AppShell(api: widget.api, onSignOut: _signOut),
        ),
      ),
    );
  }
}
