// Generates a merchant-specific Flutter source tree from the master template
// and a merchant manifest (owner directive D-023). See
// tool/merchant_generator/cli.dart for the options.
import 'dart:io';

import 'merchant_generator/cli.dart';

void main(List<String> args) => exit(runGenerator(args));
