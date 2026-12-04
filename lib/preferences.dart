// Browser localStorage on the web; a no-op elsewhere (e.g. widget tests).
export 'preferences_stub.dart' if (dart.library.js_interop) 'preferences_web.dart';
