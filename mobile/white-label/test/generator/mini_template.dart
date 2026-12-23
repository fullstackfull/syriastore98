import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/template_descriptor.dart';

/// A tiny stand-in for the master template: enough files for the platform
/// independent transforms.
FileTree miniTemplate() => FileTree()
  ..writeText('pubspec.yaml',
      'name: syriapharmacy\nversion: 1.0.0+1\n\nflutter:\n  uses-material-design: true')
  ..writeText('lib/main.dart', 'void main() {}')
  ..writeText('android/app/src/main/AndroidManifest.xml', '<manifest/>')
  ..writeText('android/key.properties.example', 'storeFile=example');

Map<String, Object?> miniDescriptorJson() => {
      'schema': 1,
      'template_id': 'mini',
      'template_version': '0.0.1',
      'include': ['lib/', 'android/', 'pubspec.yaml'],
      'exclude': <String>[],
      'never_export': ['**/*.jks', 'android/app/google-services.json'],
      'generator_owned': [
        'android/app/google-services.json',
        'white_label/merchant.defines.json',
      ],
      'residue_scan': [
        'android/',
        'white_label/',
        'assets/config/',
        'pubspec.yaml'
      ],
      'toolchain': {'flutter': '9.9.9', 'dart': '8.8.8'},
    };

TemplateDescriptor miniDescriptor() =>
    TemplateDescriptor.fromJson(miniDescriptorJson());
