import 'package:flutter/material.dart';
import 'package:ridecoop_core/ridecoop_core.dart';
import 'package:wakelock_plus/wakelock_plus.dart';

import '../api/models.dart';
import '../api/psv_models.dart';
import '../config.dart';
import '../state/engine.dart';
import '../state/route_recorder.dart';
import '../state/scope.dart';
import '../widgets/driver_map.dart';

/// Route learner: drive a bus or van route once and the app records the line, with the stops you mark on the way.
/// The recording goes to the admin panel (PSV → Recorded drives), where it is checked and published as a route.
/// Only shown to people an admin has listed as route mappers.
class RouteLearnerScreen extends StatefulWidget {
  const RouteLearnerScreen({super.key, required this.status});

  final LearnerStatus status;

  @override
  State<RouteLearnerScreen> createState() => _RouteLearnerScreenState();
}

class _RouteLearnerScreenState extends State<RouteLearnerScreen> {
  RouteRecorder? _rec;
  final _number = TextEditingController();
  final _name = TextEditingController();
  final _direction = TextEditingController();
  String? _operator;
  RouteRecording? _finished;
  String? _note;

  RouteRecorder get rec => _rec!;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_rec != null) return;
    final scope = AppScope.of(context);
    _rec = RouteRecorder(scope.api, scope.location)
      ..keepStream = (() => scope.engine.online || scope.engine.activeTrip != null)
      ..addListener(_changed);
    _operator = widget.status.operators.keys.contains('zr') ? 'zr' : widget.status.operators.keys.firstOrNull;
    final open = widget.status.recording;
    if (open != null && open.isOpen) {
      rec.resume(open);
      _awake(true);
    }
  }

  @override
  void dispose() {
    _awake(false);
    _rec?.removeListener(_changed);
    _rec?.dispose();
    _number.dispose();
    _name.dispose();
    _direction.dispose();
    super.dispose();
  }

  void _changed() {
    if (mounted) setState(() {});
  }

  void _awake(bool on) {
    if (!DriverEngine.keepAwake) return;
    (on ? WakelockPlus.enable() : WakelockPlus.disable()).catchError((Object _) {});
  }

  /// While recording, messages show in the panel (a pop-up bar would cover the buttons); otherwise in a pop-up bar.
  void _snack(String message) {
    if (_rec?.active ?? false) {
      setState(() => _note = message);
      return;
    }
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _start() async {
    FocusScope.of(context).unfocus();
    final allowed = await AppScope.of(context).location.ensurePermission();
    if (!mounted) return;
    if (!allowed) {
      _snack('Turn on location for Ride Coop Driver to record a route.');
      return;
    }
    await rec.start(operator: _operator, number: _number.text.trim(), name: _name.text.trim(), direction: _direction.text.trim());
    if (!mounted) return;
    if (rec.active) {
      _awake(true);
    } else if (rec.error != null) {
      _snack(rec.error!);
    }
  }

  Future<void> _stopHere({bool named = false}) async {
    String? name;
    if (named) {
      name = await _askName();
      if (name == null || !mounted) return;
    }
    final ok = await rec.markStop(name: name);
    if (!mounted) return;
    _snack(ok ? 'Stop ${rec.recording?.stops.length ?? ''} marked${(name ?? '').isEmpty ? '' : ' — $name'}' : (rec.error ?? 'Could not mark the stop.'));
  }

  Future<String?> _askName() {
    final c = TextEditingController();
    return showDialog<String>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Name this stop'),
        content: TextField(
          key: const Key('learner-stop-name'),
          controller: c,
          autofocus: true,
          maxLength: 120,
          textCapitalization: TextCapitalization.words,
          decoration: const InputDecoration(hintText: 'e.g. Oistins Terminal'),
          onSubmitted: (v) => Navigator.pop(ctx, v.trim()),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('Cancel')),
          TextButton(key: const Key('learner-stop-name-ok'), onPressed: () => Navigator.pop(ctx, c.text.trim()), child: const Text('Mark stop')),
        ],
      ),
    );
  }

  Future<void> _undo() async {
    final ok = await rec.undoStop();
    if (mounted) _snack(ok ? 'Last stop removed' : (rec.error ?? 'Could not remove the stop.'));
  }

  Future<bool> _confirm(String title, String body, String yes) async =>
      await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text(title),
          content: Text(body),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Keep recording')),
            TextButton(key: const Key('learner-confirm'), onPressed: () => Navigator.pop(ctx, true), child: Text(yes)),
          ],
        ),
      ) ??
      false;

  Future<void> _finish() async {
    if (!await _confirm('Finish this route?', 'Finish when you reach the end of the route. The drive is sent to the office to be checked.', 'Finish')) return;
    final ok = await rec.finish();
    if (!mounted) return;
    if (ok) {
      _awake(false);
      setState(() => _finished = rec.recording);
    } else {
      _snack(rec.error ?? 'Could not finish yet — check your connection and try again.');
    }
  }

  Future<void> _discard() async {
    if (!await _confirm('Throw this drive away?', 'Nothing from this drive will be kept.', 'Throw away')) return;
    final ok = await rec.discard();
    if (!mounted) return;
    if (ok) {
      _awake(false);
      _snack('Drive thrown away.');
    } else {
      _snack(rec.error ?? 'Could not do that. Please try again.');
    }
  }

  String _km(num metres) => '${(metres / 1000).toStringAsFixed(1)} km';

  @override
  Widget build(BuildContext context) {
    final recording = rec.active;
    return PopScope(
      // Leaving would stop the recording: finish or throw it away first.
      canPop: !recording,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) _snack('Finish the route or throw it away before leaving.');
      },
      child: Scaffold(
        appBar: AppBar(title: Text(recording ? 'Recording a route' : 'Route learner')),
        body: SafeArea(
          child: _finished != null ? _done(_finished!) : (recording ? _recordingView() : _setup()),
        ),
      ),
    );
  }

  // ---------------------------------------------------------------- before

  Widget _setup() {
    return ListView(padding: const EdgeInsets.all(20), children: [
      const Text('Record a route by driving it', style: TextStyle(fontSize: 22, fontWeight: FontWeight.bold)),
      const SizedBox(height: 8),
      const Text(
        'Start at the first stop and drive the route the way the vehicles go. Tap "Stop here" at each stop. '
        'Finish at the last stop. Record the way back as a second route.',
        style: TextStyle(color: Colors.black54),
      ),
      const SizedBox(height: 20),
      if (widget.status.operators.isNotEmpty)
        DropdownButtonFormField<String>(
          key: const Key('learner-type'),
          isExpanded: true,
          initialValue: _operator,
          decoration: const InputDecoration(labelText: 'Type of vehicle'),
          items: [for (final e in widget.status.operators.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
          onChanged: (v) => setState(() => _operator = v),
        ),
      const SizedBox(height: 12),
      TextField(key: const Key('learner-number'), controller: _number, maxLength: 16, decoration: const InputDecoration(labelText: 'Route number', hintText: '11', counterText: '')),
      const SizedBox(height: 12),
      TextField(
        key: const Key('learner-name'),
        controller: _name,
        maxLength: 160,
        textCapitalization: TextCapitalization.words,
        decoration: const InputDecoration(labelText: 'Route name', hintText: 'Bridgetown – Oistins', counterText: ''),
      ),
      const SizedBox(height: 12),
      TextField(
        key: const Key('learner-direction'),
        controller: _direction,
        maxLength: 80,
        textCapitalization: TextCapitalization.sentences,
        decoration: const InputDecoration(labelText: 'Direction', hintText: 'To Oistins', counterText: ''),
      ),
      const SizedBox(height: 8),
      const Text('You can leave these empty and fill them in at the office.', style: TextStyle(color: Colors.black54, fontSize: 13)),
      const SizedBox(height: 20),
      FilledButton.icon(
        key: const Key('learner-start'),
        onPressed: rec.busy ? null : _start,
        icon: const Icon(Icons.fiber_manual_record),
        label: Text(rec.busy ? 'Starting…' : 'Start recording'),
      ),
    ]);
  }

  // ---------------------------------------------------------------- during

  Widget _recordingView() {
    final r = rec.recording!;
    final fix = rec.lastFix;
    final me = fix == null ? null : LatLngPoint(fix.lat, fix.lng);
    final stops = r.stops.length;
    return Column(children: [
      Expanded(
        child: DriverMap(
          me: me,
          center: me ?? const LatLngPoint(AppConfig.defaultLat, AppConfig.defaultLng),
          route: rec.line.length > 1 ? List.of(rec.line) : null,
          stops: [for (final s in r.stops) s.at],
        ),
      ),
      Material(
        elevation: 8,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
            if (r.label.isNotEmpty) Text(r.label, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16)),
            const SizedBox(height: 6),
            Row(children: [
              _stat(_km(rec.distanceM), 'driven', const Key('learner-distance')),
              _stat('$stops', stops == 1 ? 'stop' : 'stops', const Key('learner-stops')),
              _stat(rec.gpsGood ? 'Good' : 'Weak', 'GPS', const Key('learner-gps'), color: rec.gpsGood ? Colors.green.shade700 : Brand.red),
            ]),
            if (rec.error != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(rec.error!, key: const Key('learner-error'), textAlign: TextAlign.center, style: const TextStyle(color: Brand.red, fontSize: 13)),
              )
            else if (_note != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(_note!, key: const Key('learner-note'), textAlign: TextAlign.center, style: const TextStyle(fontSize: 13)),
              ),
            const SizedBox(height: 10),
            FilledButton.icon(
              key: const Key('learner-stop'),
              onPressed: rec.busy ? null : () => _stopHere(),
              icon: const Icon(Icons.add_location_alt),
              label: const Text('Stop here'),
            ),
            Row(children: [
              Expanded(child: TextButton(key: const Key('learner-stop-named'), onPressed: rec.busy ? null : () => _stopHere(named: true), child: const Text('Stop with a name'))),
              Expanded(child: TextButton(key: const Key('learner-undo'), onPressed: rec.busy || stops == 0 ? null : _undo, child: const Text('Undo last stop'))),
            ]),
            Row(children: [
              Expanded(
                child: OutlinedButton(key: const Key('learner-discard'), onPressed: rec.busy ? null : _discard, child: const Text('Throw away')),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: OutlinedButton(key: const Key('learner-finish'), onPressed: rec.busy ? null : _finish, child: const Text('Finish route')),
              ),
            ]),
          ]),
        ),
      ),
    ]);
  }

  Widget _stat(String value, String label, Key key, {Color? color}) => Expanded(
        child: Column(children: [
          Text(value, key: key, style: TextStyle(fontSize: 22, fontWeight: FontWeight.bold, color: color)),
          Text(label, style: const TextStyle(color: Colors.black54, fontSize: 12)),
        ]),
      );

  // ---------------------------------------------------------------- after

  Widget _done(RouteRecording r) {
    return Padding(
      padding: const EdgeInsets.all(24),
      child: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Icon(Icons.check_circle, size: 72, color: Colors.green.shade700),
        const SizedBox(height: 12),
        const Text('Route recorded', textAlign: TextAlign.center, style: TextStyle(fontSize: 22, fontWeight: FontWeight.bold)),
        const SizedBox(height: 8),
        Text(
          '${_km(r.distanceM)} with ${r.stops.length} ${r.stops.length == 1 ? 'stop' : 'stops'}. It is now in the admin panel under PSV → Recorded drives.',
          key: const Key('learner-summary'),
          textAlign: TextAlign.center,
        ),
        const SizedBox(height: 24),
        FilledButton(
          key: const Key('learner-again'),
          onPressed: () => setState(() {
            _finished = null;
            _direction.clear();
          }),
          child: const Text('Record another route'),
        ),
        TextButton(onPressed: () => Navigator.of(context).pop(), child: const Text('Done')),
      ]),
    );
  }
}
