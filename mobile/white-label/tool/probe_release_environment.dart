// Prints how this binary resolved its environment. Used by
// tool/test_release_environment.sh, which compiles it the way a release build
// is compiled (`dart compile exe`, product mode) and checks the answer.
import 'dart:io';

import 'package:syriapharmacy/core/config/app_environment.dart';

void main() {
  final env = AppEnvironment.current;
  stdout.writeln('release_binary=${AppEnvironment.isReleaseBinary} '
      'raw_define=${AppEnvironment.rawDefine} '
      'environment=${env.name} '
      'allow_insecure_tls=${env.allowInsecureTls} '
      'overridden=${AppEnvironment.overriddenForRelease(AppEnvironment.rawDefine, releaseBinary: AppEnvironment.isReleaseBinary)}');
}
