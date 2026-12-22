import 'dart:io';
import 'package:archive/archive_io.dart';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_downloader/flutter_downloader.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:syriapharmacy/features/chat/domain/models/media_file_model.dart';
import 'package:syriapharmacy/features/chat/domain/models/message_body.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/chat/domain/models/chat_model.dart';
import 'package:syriapharmacy/features/chat/domain/models/message_model.dart';
import 'package:syriapharmacy/features/chat/domain/services/chat_service_interface.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/helper/api_checker.dart';
import 'package:syriapharmacy/helper/date_converter.dart';
import 'package:syriapharmacy/helper/image_size_checker.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/utill/app_constants.dart';
import 'package:get_thumbnail_video/index.dart';
import 'package:get_thumbnail_video/video_thumbnail.dart';
import 'package:image_picker/image_picker.dart';
import 'dart:async';
import 'package:http/http.dart' as http;
import 'package:open_file/open_file.dart';
import 'package:path_provider/path_provider.dart';
import 'package:provider/provider.dart';

enum SenderType { customer, seller, admin, deliveryMan, unknown }

class ChatController extends ChangeNotifier {
  final ChatServiceInterface? chatServiceInterface;
  ChatController({required this.chatServiceInterface});

  File? _imageFile;
  File? get imageFile => _imageFile;
  bool _isLoading = false;
  bool get isLoading => _isLoading;
  int _userTypeIndex = 0;
  int get userTypeIndex => _userTypeIndex;

  ChatModel? chatModel;
  ChatModel? deliverymanChatModel;

  ChatModel? searchChatModel;
  ChatModel? searchDeliverymanChatModel;

  bool sellerChatCall = false;
  bool deliveryChatCall = false;

  bool _isActiveSuffixIcon = false;
  bool get isActiveSuffixIcon => _isActiveSuffixIcon;

  bool _isSearchComplete = false;
  bool get isSearchComplete => _isSearchComplete;

  bool _pickedFIleCrossMaxLimit = false;
  bool get pickedFIleCrossMaxLimit => _pickedFIleCrossMaxLimit;

  bool _pickedFIleCrossMaxLength = false;
  bool get pickedFIleCrossMaxLength => _pickedFIleCrossMaxLength;

  bool _singleFIleCrossMaxLimit = false;
  bool get singleFIleCrossMaxLimit => _singleFIleCrossMaxLimit;

  List<PlatformFile>? pickedFiles;

  String _onImageOrFileTimeShowID = '';
  String get onImageOrFileTimeShowID => _onImageOrFileTimeShowID;

  bool _isClickedOnImageOrFile = false;
  bool get isClickedOnImageOrFile => _isClickedOnImageOrFile;

  bool _isClickedOnMessage = false;
  bool get isClickedOnMessage => _isClickedOnMessage;

  String _onMessageTimeShowID = '';
  String get onMessageTimeShowID => _onMessageTimeShowID;

  bool _isSending = false;
  bool get isSending => _isSending;

  Future<void> getChatList(int offset,
      {bool reload = true, int? userType}) async {
    if (reload) {
      notifyListeners();
    }

    if (offset == 1) {
      if (offset == 1 && userType == 0) {
        deliverymanChatModel = null;
      } else if (offset == 1 && userType == 1) {
        chatModel = null;
      }
      if (userType == null) {
        notifyListeners();
      }
    }

    ApiResponseModel apiResponse = await chatServiceInterface!.getChatList(
        userType != null
            ? userType == 0
                ? 'delivery-man'
                : 'seller'
            : _userTypeIndex == 0
                ? 'delivery-man'
                : 'seller',
        offset);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      if (offset == 1) {
        if (userType == 0) {
          deliverymanChatModel = null;
          deliverymanChatModel = ChatModel.fromJson(apiResponse.response!.data);
        } else {
          chatModel = null;
          chatModel = ChatModel.fromJson(apiResponse.response!.data);
        }
      } else {
        if (userType == 0) {
          deliverymanChatModel?.chat
              ?.addAll(ChatModel.fromJson(apiResponse.response!.data).chat!);
          deliverymanChatModel?.offset =
              (ChatModel.fromJson(apiResponse.response!.data).offset!);
          deliverymanChatModel?.totalSize =
              (ChatModel.fromJson(apiResponse.response!.data).totalSize!);
        } else {
          chatModel?.chat
              ?.addAll(ChatModel.fromJson(apiResponse.response!.data).chat!);
          chatModel?.offset =
              (ChatModel.fromJson(apiResponse.response!.data).offset!);
          chatModel?.totalSize =
              (ChatModel.fromJson(apiResponse.response!.data).totalSize!);
        }
      }
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    // if(userType == null){
    notifyListeners();
    // }
  }

  Future<void> searchChat(
      BuildContext context, String search, int userIndex) async {
    _isLoading = true;
    searchChatModel = null;
    searchDeliverymanChatModel = null;

    notifyListeners();
    ApiResponseModel apiResponse = await chatServiceInterface!
        .searchChat(userIndex == 0 ? 'seller' : 'delivery-man', search);
    if (apiResponse.response != null &&
        apiResponse.response?.statusCode == 200 &&
        apiResponse.response is! List) {
      if (userIndex == 0) {
        searchChatModel = null;
        searchChatModel =
            ChatModel(totalSize: 1, limit: '10', offset: '1', chat: []);

        apiResponse.response!.data
            .forEach((chat) => searchChatModel!.chat!.add(Chat.fromJson(chat)));
        searchChatModel?.chat = searchChatModel!.chat;
      } else {
        searchDeliverymanChatModel = null;
        searchDeliverymanChatModel =
            ChatModel(totalSize: 1, limit: '10', offset: '1', chat: []);

        apiResponse.response!.data.forEach((chat) =>
            searchDeliverymanChatModel!.chat!.add(Chat.fromJson(chat)));
        searchDeliverymanChatModel?.chat = searchDeliverymanChatModel!.chat;
      }
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }

    _isLoading = false;
    _isSearchComplete = true;

    notifyListeners();
  }

  MessageModel? messageModel;

  Future<void> getMessageList(BuildContext context, int? id, int offset,
      {bool reload = true, int? userType}) async {
    if (reload) {
      messageModel = null;
    }
    _isLoading = true;
    ApiResponseModel apiResponse = await chatServiceInterface!.getMessageList(
        userType != null
            ? userType == 0
                ? 'delivery-man'
                : 'seller'
            : _userTypeIndex == 0
                ? 'delivery-man'
                : 'seller',
        id,
        offset);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      final model = MessageModel.fromJson(apiResponse.response?.data);

      if (offset == 1) {
        messageModel = model;
      } else {
        messageModel?.totalSize = model.totalSize;
        messageModel?.offset = model.offset;
        messageModel?.limit = model.limit;
        messageModel?.message?.addAll(model.message ?? []);
      }
    } else {
      _isLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    _isLoading = false;
    notifyListeners();
  }

  /// Null when the message could not be sent at all (OI-043).
  ///
  /// The caller clears the input box only on a non-null answer, so a failed
  /// send leaves the shopper's text where they typed it instead of losing it.
  Future<http.StreamedResponse?> sendMessage(MessageBody messageBody,
      {int? userType}) async {
    _isSending = true;
    notifyListeners();

    try {
      final http.StreamedResponse response =
          await chatServiceInterface!.sendMessage(
              messageBody,
              userType != null
                  ? userType == 0
                      ? 'delivery-man'
                      : 'seller'
                  : _userTypeIndex == 0
                      ? 'delivery-man'
                      : 'seller',
              getXFileFromMediaFileModel(pickedMediaStored ?? []) ?? [],
              pickedFiles ?? []);

      if (response.statusCode == 200) {
        _refreshThread(messageBody.id, userType);
        getChatList(1, userType: userType);
      }
      return response;
    } catch (error) {
      debugPrint('chat upload failed (${error.runtimeType})');
      return null;
    } finally {
      // The attachments go either way: they were consumed by the attempt, and
      // a retry picks them again.
      _pickedImageFiles = [];
      pickedMediaStored = [];
      pickedFiles = [];
      _isSending = false;
      notifyListeners();
    }
  }

  /// Reloads the thread, resolving the context at the point of use: a
  /// `BuildContext` held across an `await` is what
  /// `use_build_context_synchronously` warns about, and the warning is right.
  void _refreshThread(int? id, int? userType) {
    final context = Get.context;
    if (context == null) return;
    getMessageList(context, id, 1, reload: false, userType: userType);
  }

  Future<ApiResponseModel> seenMessage(
      BuildContext context, int? sellerId, int? deliveryId) async {
    ApiResponseModel apiResponse = await chatServiceInterface!.seenMessage(
        _userTypeIndex == 0 ? sellerId! : deliveryId!,
        _userTypeIndex == 0 ? 'delivery-man' : 'seller');
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      // await getChatList(1);
    } else {
      ApiChecker.checkApi(apiResponse);
    }

    notifyListeners();
    return apiResponse;
  }

  void setUserTypeIndex(BuildContext context, int index,
      {bool searchActive = false, bool isUpdate = true}) {
    _userTypeIndex = index;
    if (!searchActive) {
      // getChatList(1);
    }

    if (isUpdate) {
      notifyListeners();
    }
  }

  List<PlatformFile> _pickedImageFiles = [];
  List<PlatformFile>? get pickedImageFile => _pickedImageFiles;
  List<MediaFileModel>? pickedMediaStored = [];

  void pickMultipleMedia(bool isRemove,
      {int? index, bool openCamera = false}) async {
    _pickedFIleCrossMaxLimit = false;
    _pickedFIleCrossMaxLength = false;
    ConfigModel? configModel =
        Provider.of<SplashController>(Get.context!, listen: false).configModel;

    if (isRemove) {
      if (index != null) {
        pickedMediaStored?.removeAt(index);
      }
    } else if (openCamera) {
      final XFile? pickedImage =
          await ImageValidationHelper.validateAndPickImage(
              source: ImageSource.gallery,
              context: Get.context!,
              imageQuality: AppConstants.imageQuality,
              maxWidth: 400);

      if (pickedImage != null) {
        pickedMediaStored?.add(MediaFileModel(
            file: pickedImage,
            thumbnailPath: pickedImage.path,
            isVideo: false));
      }
    } else {
      FilePickerResult? filePickerResult = await FilePicker.platform.pickFiles(
        type: FileType.custom,
        allowMultiple: true,
        allowedExtensions: [
          ...AppConstants.imageExtensions,
          ...AppConstants.videoExtensions,
        ],
      );

      _pickedImageFiles = filePickerResult?.files ?? [];
      List<PlatformFile> validatedFiles = [];
      bool hasInvalidFile = false;

      for (var file in _pickedImageFiles) {
        if ([
          ...AppConstants.imageExtensions,
          ...AppConstants.videoExtensions,
        ].contains(file.extension?.toLowerCase())) {
          validatedFiles.add(file);
        } else {
          hasInvalidFile = true;
        }
      }

      if (hasInvalidFile) {
        showCustomSnackBarWidget(
            '${getTranslated('invalid_file_type', Get.context!)} ',
            Get.context!,
            snackBarType: SnackBarType.error);
      }

      for (PlatformFile file in validatedFiles) {
        if (isVideoExtension(file.path ?? '')) {
          double size =
              await ImageValidationHelper.getImageSizeFromXFile(file.xFile);

          final thumbnailPath = await generateThumbnail(file.path ?? '');
          if (thumbnailPath != null &&
              size <=
                  (configModel?.systemGeneralFileUploadMaxSize ??
                      AppConstants.maxSizeOfASingleFile)) {
            pickedMediaStored?.add(MediaFileModel(
                file: file.xFile, thumbnailPath: thumbnailPath, isVideo: true));
          } else {
            showCustomSnackBarWidget(
                '${getTranslated('maximum_file_size', Get.context!)} ${(configModel?.systemImageFileUploadMaxSize ?? AppConstants.fileImageMaxLimit)}MB',
                Get.context!,
                snackBarType: SnackBarType.warning);
          }
        } else {
          double value =
              await ImageValidationHelper.getImageSizeFromXFile(file.xFile);

          if (value >
              (configModel?.systemImageFileUploadMaxSize ??
                  AppConstants.fileImageMaxLimit)) {
            showCustomSnackBarWidget(
                '${getTranslated('maximum_image_size', Get.context!)} ${(configModel?.systemImageFileUploadMaxSize ?? AppConstants.fileImageMaxLimit)}MB',
                Get.context!,
                snackBarType: SnackBarType.warning);
          } else {
            pickedMediaStored?.add(MediaFileModel(
              file: file.xFile,
              thumbnailPath: file.path,
              isVideo: false,
              isSvg: file.extension == 'svg',
            ));
          }
        }
      }
    }

    _pickedFIleCrossMaxLength = _isMediaCrossMaxLen();
    _pickedFIleCrossMaxLimit = await _isCrossMediaMaxLimit();

    notifyListeners();
  }

  Future<bool> _isCrossMediaMaxLimit() async =>
      _pickedImageFiles.length == AppConstants.maxLimitOfTotalFileSent &&
      await ImageValidationHelper.getMultipleImageSizeFromXFile(
              getXFileFromMediaFileModel(pickedMediaStored ?? []) ?? []) >
          AppConstants.maxLimitOfFileSentINConversation;

  bool _isMediaCrossMaxLen() =>
      pickedMediaStored!.length > AppConstants.maxLimitOfTotalFileSent;

  List<XFile>? getXFileFromMediaFileModel(List<MediaFileModel> mediaFileModel) {
    return mediaFileModel
        .map((model) => model.file)
        .whereType<XFile>() // Filters out any null values
        .toList();
  }

  bool isVideoExtension(String path) {
    final fileExtension = path.split('.').last.toLowerCase();

    const videoExtensions = [
      'mp4',
      'mkv',
      'avi',
      'mov',
      'flv',
      'wmv',
      'webm',
      'mpeg',
      'mpg',
      '3gp',
      'ogv'
    ];
    return videoExtensions.contains(fileExtension);
  }

  Future<String?> generateThumbnail(String filePath) async {
    final directory = await getTemporaryDirectory();

    final thumbnailPath = await VideoThumbnail.thumbnailFile(
      video: filePath, // Replace with your video URL
      thumbnailPath: directory.path,
      imageFormat: ImageFormat.PNG,
      maxHeight: 100,
      maxWidth: 200,
      quality: 1,
    );

    return thumbnailPath.path;
  }

  void showSuffixIcon(BuildContext context, String text) {
    if (text.isNotEmpty) {
      _isActiveSuffixIcon = true;
    } else if (text.isEmpty) {
      _isActiveSuffixIcon = false;
      _isSearchComplete = false;
    }
    notifyListeners();
  }

  bool isSameUserWithPreviousMessage(
      Message? previousConversation, Message currentConversation) {
    if (getSenderType(previousConversation) ==
            getSenderType(currentConversation) &&
        previousConversation?.message != null &&
        currentConversation.message != null) {
      return true;
    }
    return false;
  }

  bool isSameUserWithNextMessage(
      Message currentConversation, Message? nextConversation) {
    if (getSenderType(currentConversation) == getSenderType(nextConversation) &&
        nextConversation?.message != null &&
        currentConversation.message != null) {
      return true;
    }
    return false;
  }

  SenderType getSenderType(Message? senderData) {
    if (senderData?.sentByCustomer ?? false) {
      return SenderType.customer;
    } else if (senderData?.sentBySeller ?? false) {
      return SenderType.seller;
    } else if (senderData?.sentByAdmin ?? false) {
      return SenderType.admin;
    } else if (senderData?.sentByDeliveryman ?? false) {
      return SenderType.deliveryMan;
    } else {
      return SenderType.unknown;
    }
  }

  String getChatTime(String todayChatTimeInUtc, String? nextChatTimeInUtc) {
    String chatTime = '';
    DateTime todayConversationDateTime =
        DateConverter.isoUtcStringToLocalTimeOnly(todayChatTimeInUtc);
    DateTime nextConversationDateTime;
    DateTime currentDate = DateTime.now();

    if (nextChatTimeInUtc == null) {
      String chatTime =
          DateConverter.isoStringToLocalDateAndTime(todayChatTimeInUtc);
      return chatTime;
    } else {
      nextConversationDateTime =
          DateConverter.isoUtcStringToLocalTimeOnly(nextChatTimeInUtc);

      if (todayConversationDateTime.difference(nextConversationDateTime) <
              const Duration(minutes: 30) &&
          todayConversationDateTime.weekday ==
              nextConversationDateTime.weekday) {
        chatTime = '';
      } else if (currentDate.weekday != todayConversationDateTime.weekday &&
          DateConverter.countDays(todayConversationDateTime) < 6) {
        if ((currentDate.weekday - 1 == 0 ? 7 : currentDate.weekday - 1) ==
            todayConversationDateTime.weekday) {
          chatTime = DateConverter.convert24HourTimeTo12HourTimeWithDay(
              todayConversationDateTime, false);
        } else {
          chatTime =
              DateConverter.convertStringTimeToDate(todayConversationDateTime);
        }
      } else if (currentDate.weekday == todayConversationDateTime.weekday &&
          DateConverter.countDays(todayConversationDateTime) < 6) {
        chatTime = DateConverter.convert24HourTimeTo12HourTimeWithDay(
            todayConversationDateTime, true);
      } else {
        chatTime = DateConverter.isoStringToLocalDateAndTimeConversation(
            todayChatTimeInUtc);
      }
    }
    return chatTime;
  }

  Future<void> pickOtherFile(bool isRemove, {int? index}) async {
    _pickedFIleCrossMaxLimit = false;
    _pickedFIleCrossMaxLength = false;
    _singleFIleCrossMaxLimit = false;

    List<String> allowedFileExtensions = [
      'doc',
      'docx',
      'txt',
      'csv',
      'xls',
      'xlsx',
      'pdf',
    ];

    if (!AppConstants.demo) {
      allowedFileExtensions.addAll(['rar', 'tar', 'targz', 'zip']);
    }

    if (isRemove) {
      if (pickedFiles != null) {
        pickedFiles!.removeAt(index!);
      }
    } else {
      List<PlatformFile>? platformFile = (await FilePicker.platform.pickFiles(
        type: FileType.custom,
        allowedExtensions: allowedFileExtensions,
        allowMultiple: true,
        withReadStream: true,
      ))
          ?.files;

      List<PlatformFile> validatedFiles = [];
      bool hasInvalidFile = false;

      if (platformFile != null) {
        for (var file in platformFile) {
          double fileSize =
              ImageValidationHelper.getFileSizeFromPlatformFileToDouble(file);

          if (!hasInvalidFile &&
              fileSize >
                  (Provider.of<SplashController>(Get.context!, listen: false)
                          .configModel
                          ?.systemGeneralFileUploadMaxSize ??
                      AppConstants.maxSizeOfASingleFile)) {
            showCustomSnackBarWidget(
                '${getTranslated('maximum_file_size', Get.context!)} ${(Provider.of<SplashController>(Get.context!, listen: false).configModel?.systemGeneralFileUploadMaxSize ?? AppConstants.maxSizeOfASingleFile)}MB',
                Get.context!,
                snackBarType: SnackBarType.warning);
          } else if (allowedFileExtensions
              .contains(file.extension?.toLowerCase())) {
            validatedFiles.add(file);
          } else {
            hasInvalidFile = true;
          }
        }
      }

      if (hasInvalidFile) {
        showCustomSnackBarWidget(
            '${getTranslated('invalid_file_type', Get.context!)} ',
            Get.context!,
            snackBarType: SnackBarType.error);
      }

      pickedFiles = [];
      pickedFiles = validatedFiles;
    }

    _pickedFIleCrossMaxLimit = _isCrossedMaxFileLimit(pickedFiles);
    _pickedFIleCrossMaxLength = _isCrossedMaxFileLen(pickedFiles);
    notifyListeners();
  }

  bool _isCrossedMaxFileLimit(List<PlatformFile>? platformFile) =>
      pickedFiles?.length == AppConstants.maxLimitOfTotalFileSent &&
      platformFile != null &&
      ImageValidationHelper.getMultipleFileSizeFromPlatformFiles(platformFile) >
          AppConstants.maxLimitOfFileSentINConversation;

  bool _isCrossedMaxFileLen(List<PlatformFile>? platformFile) =>
      platformFile!.length > AppConstants.maxLimitOfTotalFileSent;

  void downloadFile(
      String url, String dir, String openFileUrl, String fileName) async {
    var snackBar = SnackBar(
      content: Text(getTranslated('downloading', Get.context!) ?? 'Downloading...'),
      backgroundColor: Colors.black54,
      duration: const Duration(seconds: 1),
    );
    ScaffoldMessenger.of(Get.context!).showSnackBar(snackBar);

    final task = await FlutterDownloader.enqueue(
      url: url,
      savedDir: dir,
      fileName: fileName,
      showNotification: true,
      saveInPublicStorage: true,
      openFileFromNotification: true,
    );

    if (kDebugMode) {
      print('-----task-----${task != null} || $openFileUrl');
    }

    if (task != null) {
      await OpenFile.open(openFileUrl);
    }
  }

  Future<void> multiDownload(List<String> urls, String zipFileName) async {
    var snackBar = SnackBar(
      content: Text(getTranslated('preparing_download', Get.context!) ??
          'Preparing download...'),
      backgroundColor: Colors.black54,
      duration: const Duration(seconds: 1),
    );
    ScaffoldMessenger.of(Get.context!).showSnackBar(snackBar);

    try {
      // Temporary directory for storing files and zip
      final tempDir = await getTemporaryDirectory();
      final zipFilePath = '${tempDir.path}/$zipFileName';

      // Download each file to temp directory
      List<File> downloadedFiles = [];
      for (var i = 0; i < urls.length; i++) {
        final fileName = 'file_$i'; // Name files uniquely
        final filePath = '${tempDir.path}/$fileName';
        await FlutterDownloader.enqueue(
          url: urls[i],
          savedDir: tempDir.path,
          fileName: fileName,
          showNotification: false,
          saveInPublicStorage: false,
        );
        downloadedFiles.add(File(filePath));
      }

      // Create ZIP file
      final encoder = ZipFileEncoder();
      encoder.create(zipFilePath);
      for (var file in downloadedFiles) {
        encoder.addFile(file);
      }
      encoder.close();

      // Notify user about downloading ZIP
      snackBar = SnackBar(
        content: Text(getTranslated('downloading_zip_file', Get.context!) ??
            'Downloading ZIP file...'),
        backgroundColor: Colors.black54,
        duration: const Duration(seconds: 2),
      );
      ScaffoldMessenger.of(Get.context!).showSnackBar(snackBar);

      // Save ZIP file to specified location
      final dir = await getExternalStorageDirectory(); // Adjust as needed
      final zipSavedPath = '${dir!.path}/$zipFileName';
      final savedZipFile = await File(zipFilePath).copy(zipSavedPath);

      // Open the ZIP file
      await OpenFile.open(savedZipFile.path);
    } catch (e) {
      debugPrint('Error: $e');
      snackBar = SnackBar(
        content: Text(getTranslated('failed_to_download_files', Get.context!) ??
            'Failed to download files'),
        backgroundColor: Colors.red,
        duration: const Duration(seconds: 2),
      );
      ScaffoldMessenger.of(Get.context!).showSnackBar(snackBar);
    }
  }

  String getChatTimeWithPrevious(Message currentChat, Message? previousChat) {
    DateTime todayConversationDateTime =
        DateConverter.isoUtcStringToLocalTimeOnly(currentChat.createdAt ?? "");

    DateTime previousConversationDateTime;

    if (previousChat?.createdAt == null) {
      return 'Not-Same';
    } else {
      previousConversationDateTime =
          DateConverter.isoUtcStringToLocalTimeOnly(previousChat!.createdAt!);
      if (kDebugMode) {
        print(
            "The Difference is ${previousConversationDateTime.difference(todayConversationDateTime) < const Duration(minutes: 30)}");
      }
      if (previousConversationDateTime.difference(todayConversationDateTime) <
              const Duration(minutes: 30) &&
          todayConversationDateTime.weekday ==
              previousConversationDateTime.weekday &&
          isSameUserWithPreviousMessage(currentChat, previousChat)) {
        return '';
      } else {
        return 'Not-Same';
      }
    }
  }

  void toggleOnClickMessage({required String onMessageTimeShowID}) {
    _onImageOrFileTimeShowID = '';
    _isClickedOnImageOrFile = false;
    if (_isClickedOnMessage && _onMessageTimeShowID != onMessageTimeShowID) {
      _onMessageTimeShowID = onMessageTimeShowID;
    } else if (_isClickedOnMessage &&
        _onMessageTimeShowID == onMessageTimeShowID) {
      _isClickedOnMessage = false;
      _onMessageTimeShowID = '';
    } else {
      _isClickedOnMessage = true;
      _onMessageTimeShowID = onMessageTimeShowID;
    }
    notifyListeners();
  }

  String? getOnPressChatTime(Message currentConversation) {
    if (currentConversation.id.toString() == _onMessageTimeShowID ||
        currentConversation.id.toString() == _onImageOrFileTimeShowID) {
      DateTime currentDate = DateTime.now();
      DateTime todayConversationDateTime =
          DateConverter.isoUtcStringToLocalTimeOnly(
              currentConversation.createdAt ?? "");

      if (currentDate.weekday != todayConversationDateTime.weekday &&
          DateConverter.countDays(todayConversationDateTime) <= 7) {
        return DateConverter.convertStringTimeToDateChatting(
            todayConversationDateTime);
      } else if (currentDate.weekday == todayConversationDateTime.weekday &&
          DateConverter.countDays(todayConversationDateTime) <= 7) {
        return DateConverter.convert24HourTimeTo12HourTime(
            todayConversationDateTime);
      } else {
        return DateConverter.isoStringToLocalDateAndTime(
            currentConversation.createdAt!);
      }
    } else {
      return null;
    }
  }

  void resetIsSearchComplete({bool isUpdate = true}) {
    _isSearchComplete = false;

    if (isUpdate) {
      notifyListeners();
    }
  }

  /// Drops everything that belongs to the signed-in shopper: the conversation
  /// lists, the search results, the message drafts and the pending
  /// attachments (SEC-9). Called by `SessionResetListener` when a session
  /// ends, so the next person on the device starts clean.
  void resetForNewSession() {
    chatModel = null;
    deliverymanChatModel = null;
    searchChatModel = null;
    searchDeliverymanChatModel = null;
    sellerChatCall = false;
    deliveryChatCall = false;
    _imageFile = null;
    _pickedImageFiles = [];
    pickedMediaStored = [];
    pickedFiles = null;
    _isSending = false;
    _isLoading = false;
    _isActiveSuffixIcon = false;
    _userTypeIndex = 0;
    notifyListeners();
  }

}
