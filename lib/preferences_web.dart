import 'package:web/web.dart' as web;

/// Tiny wrapper over browser localStorage for per-browser conveniences
/// (theme, last chosen role). Never used for anything that must be reliable:
/// reads and writes fail quietly (private mode, blocked storage, tests).
abstract final class Preferences {
  static String? read(String key) {
    try {
      return web.window.localStorage.getItem(key);
    } catch (_) {
      return null;
    }
  }

  static void write(String key, String value) {
    try {
      web.window.localStorage.setItem(key, value);
    } catch (_) {
      // Storage unavailable: the setting simply isn't remembered.
    }
  }
}
