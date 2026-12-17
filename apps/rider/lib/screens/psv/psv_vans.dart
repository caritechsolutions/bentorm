import 'dart:async';

import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart' show BitmapDescriptor;

import '../../api/api_client.dart';
import '../../api/psv_models.dart';
import '../../api/rider_api.dart';
import '../../brand.dart';
import '../../state/scope.dart';
import '../../widgets/psv_map.dart';

/// Keeps a list of the vans on the road for one route up to date while a screen is open.
class VanPoller {
  VanPoller(this.api, this.routeId, this.onChange);

  final RiderApi api;
  final String routeId;
  final VoidCallback onChange;

  static const every = Duration(seconds: 10);

  List<PsvVan> vans = const [];
  Timer? _timer;
  bool _busy = false;

  void start() {
    _load();
    _timer ??= Timer.periodic(every, (_) => _load());
  }

  void stop() {
    _timer?.cancel();
    _timer = null;
  }

  Future<void> _load() async {
    if (_busy) return;
    _busy = true;
    try {
      vans = (await api.psvVans(route: routeId)).vans;
      if (_timer != null) onChange();
    } on ApiException {
      // An older server, or no connection: no vans to show.
    } finally {
      _busy = false;
    }
  }
}

/// Map pins for vans.
List<PsvMapPin> vanPins(List<PsvVan> vans) => [
      for (final v in vans) (at: v.at, title: '${v.line} · ${v.plate}${v.direction == null ? '' : ' · ${v.direction}'}', hue: BitmapDescriptor.hueYellow),
    ];

/// "Rate the van you're in": finds the vans at the rider, and opens the rating for the one they choose.
Future<void> rateVanNearMe(BuildContext context) async {
  final scope = AppScope.of(context);
  final messenger = ScaffoldMessenger.of(context);
  void say(String text) => messenger
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(text)));

  final me = await scope.location.current();
  if (me == null) {
    say('Turn on location to rate a van: we check that you are at the van.');
    return;
  }
  List<PsvVan> near;
  try {
    final r = await scope.api.psvVans(near: me, within: 1000);
    near = r.vans.where((v) => (v.awayM ?? 0) <= r.rateWithinM).toList();
  } on ApiException catch (e) {
    say(e.status == 0 ? 'No connection. Check your internet and try again.' : e.message);
    return;
  }
  if (!context.mounted) return;
  if (near.isEmpty) {
    await showDialog<void>(
      context: context,
      builder: (ctx) => AlertDialog(
        key: const Key('psv-no-van'),
        title: const Text('No van found here'),
        content: const Text('You can rate a van when you are at or in it, and it is on Ride Coop. Not every van is on Ride Coop yet.'),
        actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('OK'))],
      ),
    );
    return;
  }
  final van = near.length == 1
      ? near.first
      : await showModalBottomSheet<PsvVan>(
          context: context,
          showDragHandle: true,
          builder: (ctx) => SafeArea(
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              const Padding(padding: EdgeInsets.fromLTRB(16, 0, 16, 8), child: Text('Which van are you in?', style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold))),
              for (final v in near)
                ListTile(
                  key: Key('psv-pick-${v.plate}'),
                  leading: const Icon(Icons.airport_shuttle),
                  title: Text('${v.plate}${(v.label ?? '').isEmpty ? '' : ' · ${v.label}'}'),
                  subtitle: Text('${v.line}${v.direction == null ? '' : ' · ${v.direction}'}'),
                  onTap: () => Navigator.pop(ctx, v),
                ),
            ]),
          ),
        );
  if (van == null || !context.mounted) return;
  await showRateVan(context, van);
}

/// The rating sheet for one van. True when the rating was sent.
Future<bool> showRateVan(BuildContext context, PsvVan van) async {
  final sent = await showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    showDragHandle: true,
    builder: (_) => _RateVanSheet(van: van),
  );
  if (sent == true && context.mounted) {
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(const SnackBar(content: Text('Thanks — your rating was sent.')));
  }
  return sent == true;
}

class _RateVanSheet extends StatefulWidget {
  const _RateVanSheet({required this.van});
  final PsvVan van;

  @override
  State<_RateVanSheet> createState() => _RateVanSheetState();
}

class _RateVanSheetState extends State<_RateVanSheet> {
  int _score = 0;
  final _comment = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    final scope = AppScope.of(context);
    setState(() {
      _busy = true;
      _error = null;
    });
    final me = await scope.location.current();
    if (!mounted) return;
    if (me == null) {
      setState(() {
        _busy = false;
        _error = 'Turn on location to rate a van: we check that you are at the van.';
      });
      return;
    }
    try {
      await scope.api.ratePsvVan(widget.van.id, _score, comment: _comment.text.trim(), at: me);
      if (mounted) Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _busy = false;
        _error = e.status == 0 ? 'No connection. Check your internet and try again.' : e.message;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final v = widget.van;
    return Padding(
      padding: EdgeInsets.fromLTRB(20, 0, 20, 20 + MediaQuery.of(context).viewInsets.bottom),
      child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('Rate ${v.plate}', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.bold)),
        Text('${v.line}${v.direction == null ? '' : ' · ${v.direction}'}${(v.label ?? '').isEmpty ? '' : ' · ${v.label}'}', style: const TextStyle(color: Colors.black54)),
        const SizedBox(height: 12),
        Row(mainAxisAlignment: MainAxisAlignment.center, children: [
          for (var i = 1; i <= 5; i++)
            IconButton(
              key: Key('psv-star-$i'),
              iconSize: 40,
              onPressed: _busy ? null : () => setState(() => _score = i),
              icon: Icon(i <= _score ? Icons.star : Icons.star_border, color: i <= _score ? Brand.yellow : Colors.black38),
            ),
        ]),
        TextField(
          key: const Key('psv-rate-comment'),
          controller: _comment,
          maxLength: 500,
          maxLines: 2,
          textCapitalization: TextCapitalization.sentences,
          decoration: const InputDecoration(labelText: 'Anything to add? (optional)', counterText: ''),
        ),
        if (_error != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(_error!, key: const Key('psv-rate-error'), style: const TextStyle(color: Brand.red))),
        const SizedBox(height: 12),
        FilledButton(
          key: const Key('psv-rate-send'),
          onPressed: _busy || _score == 0 ? null : _send,
          child: Text(_busy ? 'Sending…' : 'Send rating'),
        ),
      ]),
    );
  }
}
