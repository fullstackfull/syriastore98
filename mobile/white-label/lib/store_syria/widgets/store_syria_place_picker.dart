import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';

class StoreSyriaPlace {
  const StoreSyriaPlace(this.id, this.name);
  final int id;
  final String name;
}

/// A country, state or city chosen from the store's own list, with a search.
Future<StoreSyriaPlace?> pickStoreSyriaPlace(
  BuildContext context, {
  required String title,
  required String listKey,
  required Future<V1Envelope> Function() load,
}) =>
    showModalBottomSheet<StoreSyriaPlace>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      backgroundColor: Theme.of(context).cardColor,
      shape: const RoundedRectangleBorder(
          borderRadius: BorderRadius.vertical(top: Radius.circular(20))),
      builder: (_) => _PlaceList(title: title, listKey: listKey, load: load),
    );

class _PlaceList extends StatefulWidget {
  const _PlaceList(
      {required this.title, required this.listKey, required this.load});
  final String title;
  final String listKey;
  final Future<V1Envelope> Function() load;

  @override
  State<_PlaceList> createState() => _PlaceListState();
}

class _PlaceListState extends State<_PlaceList> {
  late Future<List<StoreSyriaPlace>> _places = _load();
  String _search = '';

  Future<List<StoreSyriaPlace>> _load() async {
    final answer = await widget.load();
    if (!answer.ok) throw V1TransportException(answer.message);
    return [
      for (final p in (answer.data[widget.listKey] as List? ?? const []))
        StoreSyriaPlace(p['id'] as int, '${p['name']}'),
    ];
  }

  @override
  Widget build(BuildContext context) => Padding(
        padding:
            EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
        child: SizedBox(
          height: MediaQuery.sizeOf(context).height * 0.7,
          child: Column(children: [
            Padding(
              padding: const EdgeInsets.all(Dimensions.paddingSizeDefault),
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(widget.title,
                        style: textBold.copyWith(
                            fontSize: Dimensions.fontSizeLarge)),
                    const SizedBox(height: Dimensions.paddingSizeSmall),
                    TextField(
                      onChanged: (v) =>
                          setState(() => _search = v.trim().toLowerCase()),
                      decoration: InputDecoration(
                        hintText: getTranslated('search', context),
                        prefixIcon: const Icon(Icons.search),
                        border: OutlineInputBorder(
                            borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                  ]),
            ),
            Expanded(
              child: FutureBuilder<List<StoreSyriaPlace>>(
                future: _places,
                builder: (context, loaded) {
                  if (loaded.connectionState != ConnectionState.done) {
                    return const Center(child: CircularProgressIndicator());
                  }
                  if (loaded.hasError) {
                    return Center(
                      child: TextButton.icon(
                        onPressed: () => setState(() => _places = _load()),
                        icon: const Icon(Icons.refresh),
                        label: Text(getTranslated('try_again', context)!),
                      ),
                    );
                  }
                  final shown = loaded.data!
                      .where((p) => p.name.toLowerCase().contains(_search))
                      .toList();
                  if (shown.isEmpty) {
                    return Center(
                        child: Text(getTranslated('no_data_found', context)!));
                  }
                  return ListView.builder(
                    itemCount: shown.length,
                    itemBuilder: (context, i) => ListTile(
                      title: Text(shown[i].name, style: textRegular),
                      onTap: () => Navigator.of(context).pop(shown[i]),
                    ),
                  );
                },
              ),
            ),
          ]),
        ),
      );
}
