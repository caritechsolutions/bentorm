#!/usr/bin/env bash
# Shows the last few trips with how they were paid, their card payments, and recent payment lines from the server log.
# Read-only. Usage:  curl -fsSL ".../scripts/diag-payments.sh?$(date +%s)" | sudo bash
set -euo pipefail
DIR="${INSTALL_DIR:-/opt/bentorm}/backend"
N="${TRIPS:-4}"
cd "$DIR"
sudo -u www-data HOME=/tmp TRIPS="$N" php artisan tinker --execute='
$n = (int) getenv("TRIPS") ?: 4;
echo "== Payment gateways ==\n";
foreach (DB::table("gateways")->where("type", "payment")->orderBy("id")->get() as $g) {
    echo "  #{$g->id} {$g->plugin} \"{$g->name}\" area=".($g->service_area_id ?? "all")." priority={$g->priority} active={$g->is_active}\n";
}
echo "\n== Last {$n} trips ==\n";
foreach (DB::table("trips")->orderByDesc("id")->limit($n)->get() as $t) {
    echo "Trip {$t->public_id}  created {$t->created_at}  status={$t->status}\n";
    echo "  pay by={$t->payment_method}  payment_status={$t->payment_status}  card_id=".($t->payment_method_id ?? "-")."\n";
    echo "  estimate={$t->estimated_fare}  hold={$t->hold_amount}  final={$t->final_fare}  owed={$t->amount_due}  {$t->currency}\n";
    $ps = DB::table("payments")->where("trip_id", $t->id)->orderBy("id")->get();
    if ($ps->isEmpty()) { echo "  (no payment records)\n"; }
    foreach ($ps as $p) {
        echo "  - {$p->purpose} via {$p->method}: amount={$p->amount} authorised=".($p->authorized_amount ?? "-")." captured=".($p->captured_amount ?? "-")." status={$p->status} gateway=".($p->gateway_id ?? "-")." ref=".($p->gateway_ref ?? "-").($p->failure_reason ? " reason=\"{$p->failure_reason}\"" : "")."\n";
    }
    echo "\n";
}
echo "== Saved cards (latest 5) ==\n";
foreach (DB::table("payment_methods")->orderByDesc("id")->limit(5)->get() as $c) {
    echo "  #{$c->id} user={$c->user_id} gateway={$c->gateway_id} {$c->brand} ...{$c->last4} status={$c->status} default={$c->is_default}\n";
}
'
echo
echo "== Recent payment lines in the server log =="
grep -hE "Stripe|Payment gateway error|Card setup" storage/logs/laravel*.log 2>/dev/null | tail -n 25 || true
