import 'package:flutter/material.dart';

import '../preferences.dart';

/// Holds the selected theme. Light Corporate is the default; the user's
/// choice of Dark Corporate is remembered in the browser.
class ThemeController extends ValueNotifier<ThemeMode> {
  static const _key = 'dots.theme';

  ThemeController() : super(Preferences.read(_key) == 'dark' ? ThemeMode.dark : ThemeMode.light);

  bool get isDark => value == ThemeMode.dark;

  void toggle() {
    value = isDark ? ThemeMode.light : ThemeMode.dark;
    Preferences.write(_key, isDark ? 'dark' : 'light');
  }
}

/// Makes the controller available to any widget below the app root.
class ThemeScope extends InheritedNotifier<ThemeController> {
  const ThemeScope({super.key, required ThemeController controller, required super.child})
      : super(notifier: controller);

  static ThemeController of(BuildContext context) =>
      context.dependOnInheritedWidgetOfExactType<ThemeScope>()!.notifier!;
}

/// The app-bar button that switches between Light Corporate and Dark Corporate.
class ThemeToggleButton extends StatelessWidget {
  const ThemeToggleButton({super.key});

  @override
  Widget build(BuildContext context) {
    final controller = ThemeScope.of(context);
    final label = controller.isDark ? 'Switch to Light Corporate' : 'Switch to Dark Corporate';
    return IconButton(
      key: const Key('theme-toggle'),
      tooltip: label,
      onPressed: controller.toggle,
      icon: Icon(controller.isDark ? Icons.light_mode_outlined : Icons.dark_mode_outlined),
    );
  }
}
