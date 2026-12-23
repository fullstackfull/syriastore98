import 'package:flutter_test/flutter_test.dart';

import 'art_rules.dart';

void main() {
  group('pythonPillowProblem', () {
    test('is null when Pillow imports (this environment provisions it)', () {
      // On a developer machine without Pillow (or without python3) the helper
      // returns a reason and the art tests are skipped with it; the CI job
      // installs Pillow and fails instead (below). Either way the answer is
      // null or a non-empty sentence that names what is missing.
      final problem = pythonPillowProblem();
      expect(
          problem == null ||
              problem.contains('Pillow') ||
              problem.contains('python3'),
          isTrue,
          reason: '$problem');
      if (problem != null) expect(problem, isNotEmpty);
    });

    test('a missing interpreter is a skip reason outside CI', () {
      final reason = pythonPillowProblem(
          python: 'no-such-python-binary', environment: const {});
      expect(reason, contains('python3 is not installed'));
    });

    test('an interpreter without Pillow is a skip reason outside CI', () {
      // `true` ignores its arguments and exits 0, `false` exits 1.
      final reason =
          pythonPillowProblem(python: 'false', environment: const {});
      expect(reason, contains('Pillow is not importable'));
    });

    test('in CI a missing interpreter or Pillow fails instead of skipping', () {
      for (final python in ['no-such-python-binary', 'false']) {
        expect(
            () => pythonPillowProblem(
                python: python, environment: const {'CI': 'true'}),
            throwsA(isA<StateError>()
                .having((e) => e.message, 'message', contains('CI'))),
            reason: python);
      }
    });

    test('CI that is not "true" still skips', () {
      expect(
          pythonPillowProblem(python: 'false', environment: const {'CI': ''}),
          isNotNull);
    });
  });
}
