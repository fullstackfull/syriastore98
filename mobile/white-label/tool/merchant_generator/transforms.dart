import 'android_transform.dart';
import 'assets_transform.dart';
import 'generator.dart';
import 'ios_transform.dart';

/// Every transform the generator applies, in order: the platform independent
/// ones, then the Android, iOS and asset writers.
final List<GeneratorTransform> allTransforms = <GeneratorTransform>[
  ...genericTransforms,
  applyAndroid,
  applyIos,
  applyAssets,
];
