import 'package:flutter/material.dart';

/// Status colors that are not part of Material's ColorScheme.
@immutable
class StatusColors extends ThemeExtension<StatusColors> {
  final Color success;
  final Color warning;
  final Color danger;
  final Color info;
  final Color neutral;

  const StatusColors({
    required this.success,
    required this.warning,
    required this.danger,
    required this.info,
    required this.neutral,
  });

  @override
  StatusColors copyWith({Color? success, Color? warning, Color? danger, Color? info, Color? neutral}) =>
      StatusColors(
        success: success ?? this.success,
        warning: warning ?? this.warning,
        danger: danger ?? this.danger,
        info: info ?? this.info,
        neutral: neutral ?? this.neutral,
      );

  @override
  StatusColors lerp(StatusColors? other, double t) {
    if (other == null) return this;
    return StatusColors(
      success: Color.lerp(success, other.success, t)!,
      warning: Color.lerp(warning, other.warning, t)!,
      danger: Color.lerp(danger, other.danger, t)!,
      info: Color.lerp(info, other.info, t)!,
      neutral: Color.lerp(neutral, other.neutral, t)!,
    );
  }
}

extension StatusColorsX on BuildContext {
  StatusColors get status => Theme.of(this).extension<StatusColors>()!;
}

/// Light Corporate (default) and Dark Corporate themes.
abstract final class AppTheme {
  // Light Corporate palette: navy, steel blue, cool greys on white.
  static const _lightScheme = ColorScheme(
    brightness: Brightness.light,
    primary: Color(0xFF1F3A5F),
    onPrimary: Color(0xFFFFFFFF),
    primaryContainer: Color(0xFFDCE6F2),
    onPrimaryContainer: Color(0xFF0E2340),
    secondary: Color(0xFF2F6F8F),
    onSecondary: Color(0xFFFFFFFF),
    secondaryContainer: Color(0xFFD7EAF2),
    onSecondaryContainer: Color(0xFF0D3446),
    tertiary: Color(0xFF6B5B95),
    onTertiary: Color(0xFFFFFFFF),
    error: Color(0xFFB3261E),
    onError: Color(0xFFFFFFFF),
    errorContainer: Color(0xFFF9DEDC),
    onErrorContainer: Color(0xFF410E0B),
    surface: Color(0xFFFFFFFF),
    onSurface: Color(0xFF1B2430),
    onSurfaceVariant: Color(0xFF55606E),
    surfaceContainerLowest: Color(0xFFFFFFFF),
    surfaceContainerLow: Color(0xFFF7F9FB),
    surfaceContainer: Color(0xFFF1F4F8),
    surfaceContainerHigh: Color(0xFFE9EEF4),
    surfaceContainerHighest: Color(0xFFE2E8EF),
    outline: Color(0xFFC3CCD7),
    outlineVariant: Color(0xFFDDE3EA),
    inverseSurface: Color(0xFF26313F),
    onInverseSurface: Color(0xFFF1F4F8),
    shadow: Color(0xFF000000),
  );

  // Dark Corporate palette: deep navy surfaces with soft blue accents.
  static const _darkScheme = ColorScheme(
    brightness: Brightness.dark,
    primary: Color(0xFF8FB4E3),
    onPrimary: Color(0xFF0B2240),
    primaryContainer: Color(0xFF243B5A),
    onPrimaryContainer: Color(0xFFD6E4F7),
    secondary: Color(0xFF7FC0D6),
    onSecondary: Color(0xFF06303F),
    secondaryContainer: Color(0xFF1E4252),
    onSecondaryContainer: Color(0xFFCDEAF4),
    tertiary: Color(0xFFBBAEE0),
    onTertiary: Color(0xFF2A1F4A),
    error: Color(0xFFF2B8B5),
    onError: Color(0xFF601410),
    errorContainer: Color(0xFF8C1D18),
    onErrorContainer: Color(0xFFF9DEDC),
    surface: Color(0xFF131C28),
    onSurface: Color(0xFFE3E8EF),
    onSurfaceVariant: Color(0xFFA7B2C0),
    surfaceContainerLowest: Color(0xFF0D141E),
    surfaceContainerLow: Color(0xFF172231),
    surfaceContainer: Color(0xFF1B2737),
    surfaceContainerHigh: Color(0xFF223042),
    surfaceContainerHighest: Color(0xFF2A394D),
    outline: Color(0xFF3A4A5F),
    outlineVariant: Color(0xFF2C3A4C),
    inverseSurface: Color(0xFFE3E8EF),
    onInverseSurface: Color(0xFF1B2430),
    shadow: Color(0xFF000000),
  );

  static ThemeData lightCorporate() => _build(
        _lightScheme,
        scaffold: const Color(0xFFF4F6F9),
        status: const StatusColors(
          success: Color(0xFF2E7D32),
          warning: Color(0xFFB26A00),
          danger: Color(0xFFC62828),
          info: Color(0xFF1565C0),
          neutral: Color(0xFF607080),
        ),
      );

  static ThemeData darkCorporate() => _build(
        _darkScheme,
        scaffold: const Color(0xFF0E1621),
        status: const StatusColors(
          success: Color(0xFF6CC070),
          warning: Color(0xFFF2B35B),
          danger: Color(0xFFF07B7B),
          info: Color(0xFF7DB3F0),
          neutral: Color(0xFF93A1B3),
        ),
      );

  static ThemeData _build(ColorScheme scheme, {required Color scaffold, required StatusColors status}) {
    final base = ThemeData(useMaterial3: true, colorScheme: scheme, brightness: scheme.brightness);
    final shape = RoundedRectangleBorder(borderRadius: BorderRadius.circular(8));
    return base.copyWith(
      scaffoldBackgroundColor: scaffold,
      extensions: [status],
      appBarTheme: AppBarTheme(
        backgroundColor: scheme.brightness == Brightness.light ? scheme.primary : scheme.surfaceContainerLow,
        foregroundColor: scheme.brightness == Brightness.light ? scheme.onPrimary : scheme.onSurface,
        elevation: 0,
        scrolledUnderElevation: 0,
        centerTitle: false,
        titleTextStyle: base.textTheme.titleLarge?.copyWith(
          fontWeight: FontWeight.w600,
          color: scheme.brightness == Brightness.light ? scheme.onPrimary : scheme.onSurface,
        ),
      ),
      cardTheme: CardThemeData(
        color: scheme.surface,
        elevation: 0,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(10),
          side: BorderSide(color: scheme.outlineVariant),
        ),
      ),
      navigationRailTheme: NavigationRailThemeData(
        backgroundColor: scheme.surface,
        indicatorColor: scheme.primaryContainer,
        selectedIconTheme: IconThemeData(color: scheme.onPrimaryContainer),
        selectedLabelTextStyle: TextStyle(color: scheme.onSurface, fontWeight: FontWeight.w600),
      ),
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: scheme.surface,
        indicatorColor: scheme.primaryContainer,
      ),
      dividerTheme: DividerThemeData(color: scheme.outlineVariant, space: 1),
      filledButtonTheme: FilledButtonThemeData(style: FilledButton.styleFrom(shape: shape)),
      outlinedButtonTheme: OutlinedButtonThemeData(style: OutlinedButton.styleFrom(shape: shape)),
      textButtonTheme: TextButtonThemeData(style: TextButton.styleFrom(shape: shape)),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: scheme.surfaceContainerLow,
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(8)),
        enabledBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(8),
          borderSide: BorderSide(color: scheme.outline),
        ),
      ),
      chipTheme: base.chipTheme.copyWith(shape: StadiumBorder(side: BorderSide(color: scheme.outlineVariant))),
      snackBarTheme: const SnackBarThemeData(behavior: SnackBarBehavior.floating),
      dataTableTheme: DataTableThemeData(
        headingTextStyle: base.textTheme.labelLarge?.copyWith(
          color: scheme.onSurfaceVariant,
          fontWeight: FontWeight.w600,
        ),
      ),
    );
  }
}
