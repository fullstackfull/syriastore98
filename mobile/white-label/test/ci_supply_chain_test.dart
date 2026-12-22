import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// What is wrong with the workflow step that provisions Pillow for the art
/// tests (comments are ignored). The step must create ONE virtual environment,
/// install the pinned Pillow with THAT environment's pip (a bare `pip install`
/// is refused on a PEP 668 system Python), put THAT environment's `bin` on
/// `GITHUB_PATH` (so `python3` finds Pillow), all in one step, and run before
/// the `flutter test` step.
List<String> pillowStepProblems(String text) {
  final lines = text
      .split('\n')
      .where((l) => !l.trimLeft().startsWith('#'))
      .toList(growable: false);
  final venv = RegExp(r'^\s*python3 -m venv "([^"]+)"\s*$');
  final venvAt = lines.indexWhere(venv.hasMatch);
  if (venvAt < 0) return ['no `python3 -m venv "<dir>"` line'];
  final dir = venv.firstMatch(lines[venvAt])!.group(1)!;
  final problems = <String>[];

  final stepEnd = lines.indexWhere(
      (l) => RegExp(r'^\s*- (name|uses|run):').hasMatch(l), venvAt + 1);
  final step = lines.sublist(venvAt, stepEnd < 0 ? lines.length : stepEnd);
  // Pillow must be pinned and installed with this environment's pip. Other
  // pinned packages may follow on the same line (pypdf, for the PDF fixture
  // check); an unpinned one must not.
  final pip = RegExp('^\\s*"${RegExp.escape(dir)}/bin/pip" install '
      r'[^\n]*Pillow==\d+\.\d+\.\d+'
      r'(\s+[A-Za-z0-9_.-]+==[0-9][\w.]*)*\s*$');
  final path = RegExp('^\\s*echo "${RegExp.escape(dir)}/bin" '
      r'>> "\$GITHUB_PATH"\s*$');
  final pipAt = step.indexWhere(pip.hasMatch);
  final pathAt = step.indexWhere(path.hasMatch);
  if (pipAt < 0) {
    problems.add('Pillow is not installed with the created environment\'s pip');
  }
  if (pathAt < 0) {
    problems.add('the environment\'s bin is not appended to GITHUB_PATH');
  }
  if (pipAt >= 0 && pathAt >= 0 && pathAt < pipAt) {
    problems.add('GITHUB_PATH is set before Pillow is installed');
  }

  final testAt =
      lines.indexWhere((l) => RegExp(r'^\s*run: flutter test\b').hasMatch(l));
  if (testAt < 0) {
    problems.add('no `run: flutter test` step');
  } else if (venvAt > testAt) {
    problems.add('the environment is created after the tests run');
  }
  return problems;
}

/// What is wrong with a workflow's use of the repository token and secrets
/// (comments are ignored): a workflow must declare a read-only token, no job
/// may ask for more, no checkout may keep the token in `.git`, and nothing may
/// read a secret or run on `pull_request_target`.
List<String> workflowTokenProblems(String text) {
  final code =
      text.split('\n').where((l) => !l.trimLeft().startsWith('#')).join('\n');
  final problems = <String>[];
  if (code.contains('pull_request_target')) {
    problems.add('uses pull_request_target');
  }
  // `(?<!\w)`: a script called scan_secrets.sh is not a read of the secrets
  // context.
  if (RegExp(r'(?<!\w)secrets\s*[.\[]|secrets:\s*inherit|toJSON\(\s*secrets')
      .hasMatch(code)) {
    problems.add('reads secrets');
  }
  if (!RegExp(r'^permissions:\s*\n\s+contents:\s*read\s*$', multiLine: true)
      .hasMatch(code)) {
    problems.add('no top-level read-only permissions block');
  }
  if (RegExp(r':\s*write(-all)?\s*$', multiLine: true).hasMatch(code)) {
    problems.add('asks for a write permission');
  }
  final steps = code.split(RegExp(
      r'^\s*- (?=(name|uses|run|id|if|env|with|shell|working-directory):)',
      multiLine: true));
  for (final step in steps) {
    if (step.contains('actions/checkout@') &&
        !step.contains('persist-credentials: false')) {
      problems.add('a checkout step keeps the token in .git');
    }
  }
  return problems;
}

/// Supply-chain pins (CI-2): what the build downloads and runs is named by
/// content, not by a moving label.
void main() {
  _formatGateCoversFirstPartyCode();
  final workflows = Directory('.github/workflows')
      .listSync()
      .whereType<File>()
      .where((f) => f.path.endsWith('.yml') || f.path.endsWith('.yaml'))
      .toList();

  test('there is at least one workflow to check', () {
    expect(workflows, isNotEmpty);
  });

  group('GitHub Actions', () {
    final uses = <String, List<String>>{
      for (final f in workflows)
        f.path: RegExp(r'^\s*-?\s*uses:\s*(.+?)\s*$', multiLine: true)
            .allMatches(f.readAsStringSync())
            .map((m) => m.group(1)!)
            .toList(),
    };

    test(
        'every third-party action is pinned to a full commit SHA with its '
        'release named in a comment', () {
      for (final entry in uses.entries) {
        for (final u in entry.value) {
          if (u.startsWith('./')) continue; // local action
          expect(
              u,
              matches(
                  RegExp(r'^[\w.-]+/[\w./-]+@[0-9a-f]{40} # v\d+\.\d+\.\d+$')),
              reason:
                  '${entry.key}: "$u" must be owner/repo@<40-hex> # vX.Y.Z');
        }
      }
    });

    test(
        'no workflow runs untrusted pull-request code with secrets or a write token',
        () {
      for (final f in workflows) {
        expect(workflowTokenProblems(f.readAsStringSync()), isEmpty,
            reason: f.path);
      }
    });

    group('the token checks can fail (mutants of the real workflow)', () {
      final real = File('.github/workflows/flutter-ci.yml').readAsStringSync();
      final checkout = 'persist-credentials: false';
      final secondCheckout = real.lastIndexOf(checkout);

      final mutants = <String, String>{
        'the second checkout keeps its token': real.replaceRange(
            secondCheckout, secondCheckout + checkout.length, 'fetch-depth: 1'),
        'a job asks for a write token': real.replaceFirst('timeout-minutes: 30',
            'timeout-minutes: 30\n    permissions:\n      contents: write'),
        'write-all': real.replaceFirst(
            RegExp(r'^permissions:\n  contents: read', multiLine: true),
            'permissions: write-all\n# contents: read'),
        'the read-only block is only a comment': real.replaceFirst(
            RegExp(r'^permissions:\n  contents: read', multiLine: true),
            '# permissions:\n#   contents: read'),
        'a secret without the usual spacing':
            '$real\n      - run: echo \${{secrets.TOKEN}}\n',
        'a secret by index':
            "$real\n      - run: echo \${{ secrets['TOKEN'] }}\n",
        'secrets: inherit': '$real\n    secrets: inherit\n',
        'pull_request_target':
            real.replaceFirst('pull_request:', 'pull_request_target:'),
      };
      test('a script whose name ends in secrets is not a secrets read', () {
        expect(
            workflowTokenProblems(
                '$real\n      - run: ./tool/scan_secrets.sh\n'),
            isEmpty);
      });
      test('the real workflow passes', () {
        expect(workflowTokenProblems(real), isEmpty);
      });
      mutants.forEach((name, text) {
        test(name, () {
          expect(text, isNot(real), reason: 'the mutant must differ');
          expect(workflowTokenProblems(text), isNotEmpty);
        });
      });
    });
  });

  group('Gradle wrapper', () {
    final props = File('android/gradle/wrapper/gradle-wrapper.properties')
        .readAsStringSync();

    test('downloads over https and verifies the distribution checksum', () {
      final url = RegExp(r'^distributionUrl=(.+)$', multiLine: true)
          .firstMatch(props)!
          .group(1)!
          .replaceAll(r'\', '');
      expect(
          url, startsWith('https://services.gradle.org/distributions/gradle-'));
      expect(url, endsWith('.zip'));
      expect(
          props,
          matches(RegExp(r'^distributionSha256Sum=[0-9a-f]{64}$',
              multiLine: true)));
    });
  });

  group('Python tooling', () {
    final workflow =
        File('.github/workflows/flutter-ci.yml').readAsStringSync();

    test('the art tests get a pinned Pillow before the suite runs', () {
      final install = RegExp(r'^\s*"[^"]+/bin/pip" install[^\n]*Pillow==\d+\.',
              multiLine: true)
          .firstMatch(workflow);
      expect(install, isNotNull, reason: 'Pillow must be installed in CI');
    });

    test('it goes into a virtual environment that python3 then finds', () {
      expect(pillowStepProblems(workflow), isEmpty);
    });

    // Each mutant below used to pass the guard and would fail on a clean
    // runner (the art tests throw there instead of skipping).
    group('the guard rejects', () {
      const venv = r'python3 -m venv "$RUNNER_TEMP/art-venv"';
      const pip = r'"$RUNNER_TEMP/art-venv/bin/pip" install '
          '--disable-pip-version-check Pillow==12.3.0 pypdf==6.17.0';
      const path = r'echo "$RUNNER_TEMP/art-venv/bin" >> "$GITHUB_PATH"';

      String mutated(String Function(String) change) {
        final out = change(workflow);
        expect(out, isNot(workflow), reason: 'the mutation must change it');
        return out;
      }

      test('a bare pip install (refused on a PEP 668 system Python)', () {
        final text = mutated((w) => w.replaceFirst(
            r'"$RUNNER_TEMP/art-venv/bin/pip" install', 'pip install'));
        expect(pillowStepProblems(text), isNotEmpty);
      });

      test('a GITHUB_PATH entry without /bin', () {
        final text = mutated((w) => w.replaceFirst(
            r'echo "$RUNNER_TEMP/art-venv/bin" >>',
            r'echo "$RUNNER_TEMP/art-venv" >>'));
        expect(pillowStepProblems(text), isNotEmpty);
      });

      test('a venv created somewhere else than the one installed into', () {
        final text = mutated((w) => w.replaceFirst(
            r'python3 -m venv "$RUNNER_TEMP/art-venv"',
            r'python3 -m venv "$RUNNER_TEMP/other-venv"'));
        expect(pillowStepProblems(text), isNotEmpty);
      });

      test('an install line that is only a comment', () {
        final text = mutated((w) => w.replaceFirst(pip, '# $pip'));
        expect(pillowStepProblems(text), isNotEmpty);
      });

      test('a path line that is only a comment', () {
        final text = mutated((w) => w.replaceFirst(path, '# $path'));
        expect(pillowStepProblems(text), isNotEmpty);
      });

      test('a step that is missing altogether', () {
        final text = mutated((w) => w.replaceFirst(venv, ''));
        expect(pillowStepProblems(text), isNotEmpty);
      });

      test('the environment created after the tests', () {
        String steps(List<String> order) => [
              'jobs:',
              '  check:',
              '    steps:',
              for (final step in order) ...[
                if (step == 'test') ...[
                  '      - name: Test',
                  '        run: flutter test --reporter expanded',
                ] else ...[
                  '      - name: Pillow',
                  '        run: |',
                  '          $venv',
                  '          $pip',
                  '          $path',
                ],
              ],
            ].join('\n');
        expect(pillowStepProblems(steps(['pillow', 'test'])), isEmpty,
            reason: 'the synthetic workflow is valid in the right order');
        expect(pillowStepProblems(steps(['test', 'pillow'])), isNotEmpty);
      });
    });
  });

  group('Flutter toolchain', () {
    final script = File('tool/setup_dev_env.sh').readAsStringSync();
    final workflow =
        File('.github/workflows/flutter-ci.yml').readAsStringSync();

    test('the installer and CI name the same Flutter version', () {
      final installer = RegExp(r'^FLUTTER_VERSION="([^"]+)"', multiLine: true)
          .firstMatch(script)!
          .group(1);
      final ci =
          RegExp(r"flutter-version: '([^']+)'").firstMatch(workflow)!.group(1);
      expect(ci, installer);
    });

    test(
        'the installer pins the archive by SHA-256 and checks it before extracting',
        () {
      expect(
          script,
          matches(RegExp(
              r'FLUTTER_ARCHIVE_SHA256="\$\{FLUTTER_ARCHIVE_SHA256:-[0-9a-f]{64}\}"')));
      expect(script.indexOf('CHECKSUM MISMATCH'), greaterThan(0));
      expect(script.indexOf('CHECKSUM MISMATCH'),
          lessThan(script.indexOf('tar -xJf')),
          reason: 'the archive is verified before it is unpacked');
    });
  });

  group('the Java release an Android build runs on', () {
    // `android/` compiles against a fixed Java release, and Gradle cannot
    // target a release newer than the JDK running it. A GitHub runner has
    // several JDKs installed and makes one of them JAVA_HOME; which one is the
    // image's choice, not ours. A workflow that builds Android therefore has to
    // select the release the build asks for — logging `java -version` records
    // the problem without avoiding it.
    final required = RegExp(
            r'(?:source|target)Compatibility\s*=\s*JavaVersion\.VERSION_(\d+)')
        .firstMatch(File('android/app/build.gradle.kts').readAsStringSync())!
        .group(1)!;

    final gradleBuilding = workflows
        .where((f) =>
            f.readAsStringSync().contains('flutter build apk') ||
            f.readAsStringSync().contains('flutter build appbundle') ||
            f.readAsStringSync().contains('gradlew'))
        .toList();

    test('there is a workflow that builds Android', () {
      expect(gradleBuilding, isNotEmpty,
          reason: 'otherwise this group is vacuous and would stay green '
              'through any regression');
    });

    for (final f in gradleBuilding) {
      test('${f.uri.pathSegments.last} selects JDK $required', () {
        final text = f.readAsStringSync();
        expect(text, contains('JAVA_HOME_${required}_X64'),
            reason: 'the workflow must point JAVA_HOME at the runner\'s JDK '
                '$required (the release android/ compiles against); the image '
                'default is not guaranteed to be it');
        expect(text, contains(r'>> "$GITHUB_ENV"'),
            reason: 'selecting it for one step is not selecting it for the '
                'build step');
      });
    }
  });

  group('the iOS verification workflow', () {
    // OI-062 / P3-4. This workflow is the project's only route to a real Xcode
    // build: nothing in the Linux container can do it. `workflow_dispatch` is
    // not that route on its own — GitHub offers the Run button only for a
    // workflow that is on the DEFAULT branch, and this project may neither
    // push to `main` nor merge its pull request to expose one. So the workflow
    // must also start from a push on the development branch, and a
    // push-triggered run must still know what to build: a push carries no
    // inputs, so any job step that reads `inputs.target` directly would
    // compare against an empty string and silently build the wrong thing.
    final ios = File('.github/workflows/ios-verify.yml').readAsStringSync();
    final body =
        ios.split('\n').where((l) => !l.trimLeft().startsWith('#')).join('\n');

    test('can be started without pushing to the default branch', () {
      expect(body, contains('workflow_dispatch:'),
          reason: 'the owner must still be able to start it by hand once it '
              'reaches the default branch');
      final push = body.indexOf('\n  push:');
      expect(push, greaterThan(0),
          reason: 'a push trigger is the only way to start this job while the '
              'workflow is not on the default branch');
      // Scoped to the development branch: this must not start on `main`, and
      // it must not start for every branch somebody pushes.
      final jobs = body.indexOf('\njobs:');
      final triggers = body.substring(push, jobs);
      expect(triggers, contains('claude/'));
      expect(triggers, isNot(contains('main')));
      expect(triggers, contains('paths:'),
          reason: 'a documentation-only push should not start an Xcode build');
    });

    test('a push-triggered run still knows what it is building', () {
      final jobs = body.substring(body.indexOf('\njobs:'));
      // Exactly one place may read the input, and it is the default.
      expect(RegExp(r'inputs\.target').allMatches(jobs).length, 1,
          reason: 'every step must read the resolved TARGET, not the raw '
              'input, or a push (which has no inputs) builds an empty target');
      expect(jobs, contains("TARGET: \${{ inputs.target || 'template' }}"));
      expect(jobs, contains("env.TARGET == 'merchant-export'"));
      expect(jobs, contains(r'if [ "$TARGET" = "merchant-export" ]'));
    });

    test('a push can never start a billed macOS runner', () {
      // The decision (D-023) is that both repositories are public, and
      // standard GitHub-hosted runners — macOS included — are free for public
      // repositories. The current *state* is not that: the GitHub API reports
      // this repository as private (OI-060, still open on 2026-10-28), and on
      // a private repository macOS minutes are billed at a multiple of Linux
      // minutes against the owner's quota. This project may not create paid
      // resources, so the job refuses to start by itself unless the repository
      // is public; the owner can always start it by hand, which is their own
      // decision to spend.
      final jobs = body.substring(body.indexOf('\njobs:'));
      expect(jobs, contains("github.event_name == 'workflow_dispatch'"));
      expect(jobs, contains('github.event.repository.private == false'),
          reason: 'without this guard, a push to a private repository starts a '
              'macOS runner on the owner\'s bill');
      // The guard has to be on the job, not inside a step: a step-level skip
      // would already have allocated the runner.
      final firstStep = jobs.indexOf('    steps:');
      expect(
          jobs.indexOf('github.event.repository.private'), lessThan(firstStep),
          reason: 'the guard must be job-level, before a runner is allocated');
    });

    test('it builds on a macOS runner and signs nothing', () {
      final jobs = body.substring(body.indexOf('\njobs:'));
      expect(jobs, contains('runs-on: macos-latest'),
          reason: 'standard runners, macOS included, are free for public '
              'repositories; a larger runner would be billed');
      expect(jobs, contains('--no-codesign'));
      // No signing material may be referenced at all.
      for (final forbidden in const [
        'secrets.',
        'p12',
        'provisioning',
        'KEYCHAIN',
      ]) {
        expect(jobs, isNot(contains(forbidden)),
            reason: 'this job proves the project compiles on Apple\'s '
                'toolchain; it must never handle signing material');
      }
    });
  });
}

/// The format gate is a hand-maintained list of paths on one line of
/// `flutter-ci.yml` (the project formats only the code this work created;
/// inherited files are deliberately left alone, `.claude/rules/`). A list
/// maintained by hand drifts: twelve first-party files were outside it when
/// this test was written, including both PDF preview widgets, their tests and
/// the parity-fixture generator — they happened to be formatted, so nothing
/// broke, but nothing would have said so either. That is the second blind spot
/// in this gate in three sessions; the first was an exit code swallowed by a
/// pipe.
///
/// "First-party" is derived, not declared: every `.dart` file this branch added
/// since its baseline commit. So a new file is covered the moment it is
/// committed, and an inherited file never enters the list.
void _formatGateCoversFirstPartyCode() {
  group('the CI format gate', () {
    const baseline = '9b4206c'; // where this branch left main

    late List<String> gated;
    late List<String> firstParty;

    setUpAll(() {
      final line = File('.github/workflows/flutter-ci.yml')
          .readAsLinesSync()
          .firstWhere((l) => l.contains('--set-exit-if-changed'));
      gated = line
          .split('--set-exit-if-changed')
          .last
          .trim()
          .split(RegExp(r'\s+'))
          .where((p) => p.isNotEmpty)
          .toList();

      final added = Process.runSync('git', [
        'log',
        '--diff-filter=A',
        '--name-only',
        '--format=',
        '$baseline..HEAD',
        '--',
        '*.dart',
      ]);
      final live = Process.runSync('git', ['ls-files', '*.dart']);
      final tracked = (live.stdout as String)
          .split('\n')
          .where((p) => p.isNotEmpty)
          .toSet();
      firstParty = (added.stdout as String)
          .split('\n')
          .map((p) => p.trim())
          .where((p) => p.isNotEmpty && tracked.contains(p))
          .toSet()
          .toList()
        ..sort();
    });

    test('the workflow still has a format step with a path list', () {
      expect(gated, isNotEmpty);
      expect(firstParty.length, greaterThan(100),
          reason: 'this branch has added hundreds of Dart files; an empty or '
              'tiny list means the derivation broke, not that the work shrank');
    });

    test('every Dart file this branch added is inside the gate', () {
      bool covered(String path) => gated.any(
          (g) => path == g || path.startsWith(g.endsWith('/') ? g : '$g/'));

      final uncovered = firstParty.where((p) => !covered(p)).toList();
      expect(uncovered, isEmpty,
          reason: 'these first-party files are not formatted by CI; add them '
              '(or their directory) to the format step in '
              '.github/workflows/flutter-ci.yml:\n  ${uncovered.join('\n  ')}');
    });

    test('the gate names nothing that no longer exists', () {
      final missing = gated
          .where((g) => !File(g).existsSync() && !Directory(g).existsSync())
          .toList();
      expect(missing, isEmpty,
          reason: 'a path in the format list that is gone makes the step fail '
              'for a reason unrelated to formatting: ${missing.join(', ')}');
    });
  });
}
