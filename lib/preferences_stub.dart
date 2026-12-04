/// Non-web fallback (unit tests, desktop): nothing is remembered.
abstract final class Preferences {
  static String? read(String key) => null;
  static void write(String key, String value) {}
}
