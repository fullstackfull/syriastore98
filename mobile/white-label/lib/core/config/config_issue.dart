/// A problem found while validating configuration.
///
/// Validation never throws: callers get a list of issues and decide whether
/// an `error` is fatal for them (a release build) or merely logged (a
/// developer running with partial configuration).
class ConfigIssue {
  const ConfigIssue._(this.severity, this.code, this.message, {this.field});

  /// An issue whose severity is decided by the caller (for example "error in a
  /// release build, warning while developing").
  const ConfigIssue(ConfigSeverity severity, String code, String message,
      {String? field})
      : this._(severity, code, message, field: field);

  const ConfigIssue.error(String code, String message, {String? field})
      : this._(ConfigSeverity.error, code, message, field: field);

  const ConfigIssue.warning(String code, String message, {String? field})
      : this._(ConfigSeverity.warning, code, message, field: field);

  final ConfigSeverity severity;

  /// Stable machine-readable identifier, e.g. `api_base_url_not_https`.
  final String code;

  /// Human-readable explanation, safe to log (never contains secret values).
  final String message;

  /// Dotted path of the offending field when there is one, e.g. `api.base_url`.
  final String? field;

  bool get isError => severity == ConfigSeverity.error;

  @override
  String toString() =>
      '${severity.name.toUpperCase()} $code${field == null ? '' : ' ($field)'}: $message';
}

enum ConfigSeverity { warning, error }

extension ConfigIssueList on List<ConfigIssue> {
  bool get hasErrors => any((issue) => issue.isError);
  List<ConfigIssue> get errors => where((issue) => issue.isError).toList();
  List<ConfigIssue> get warnings => where((issue) => !issue.isError).toList();
}
