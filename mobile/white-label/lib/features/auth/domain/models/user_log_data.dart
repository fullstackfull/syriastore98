/// What "remember me" keeps between sessions: the sign-in IDENTIFIER only.
///
/// The password is held in memory for the duration of one login and is never
/// serialised. Earlier builds wrote it in plaintext into SharedPreferences
/// (key `user_log_data`) where it survived logout; [fromJson] therefore also
/// ignores a `password` entry left by those builds, and
/// `AuthRepository.getUserEmail` scrubs the stored record on first read.
class UserLogData {
  String? countryCode;
  String? phoneNumber;
  String? email;

  /// In-memory only. Never written by [toJson], never restored by [fromJson].
  String? password;

  UserLogData({this.countryCode, this.phoneNumber, this.email, this.password});

  UserLogData.fromJson(Map<String, dynamic> json) {
    countryCode = json['country_code'];
    phoneNumber = json['phone_number'];
    email = json['email'];
  }

  Map<String, dynamic> toJson() {
    final Map<String, dynamic> data = <String, dynamic>{};
    data['country_code'] = countryCode;
    data['phone_number'] = phoneNumber;
    data['email'] = email;
    return data;
  }
}
