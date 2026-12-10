<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Models\TillDevice;
use App\Models\User;
use App\Notifications\StoreAlert;
use App\Support\CurrentStore;
use App\Support\Local;
use Illuminate\Console\Command;

/**
 * Tells owners and managers about a till that holds offline sales and hasn't
 * been heard from for TillDevice::QUIET_AFTER_HOURS: those sales are only on
 * that device until it is back online. Once per silence; a new report from
 * the device resets it. Runs hourly.
 */
class TillsQuiet extends Command
{
    protected $signature = 'tills:quiet';

    protected $description = 'Warn owners about tills holding unsent offline sales that have gone quiet';

    public function handle(): int
    {
        $alerts = 0;

        Store::query()->each(function (Store $store) use (&$alerts) {
            CurrentStore::run($store, function () use ($store, &$alerts) {
                $quiet = TillDevice::query()
                    ->with(['branch:id,name', 'user:id,name'])
                    ->where(fn ($q) => $q->where('waiting', '>', 0)->orWhere('problems', '>', 0))
                    ->whereNull('alerted_at')
                    ->where('reported_at', '<', now()->subHours(TillDevice::QUIET_AFTER_HOURS))
                    ->get();
                if ($quiet->isEmpty()) {
                    return;
                }

                $people = User::inCurrentStore()->whereIn('role', ['owner', 'manager'])->where('staff_status', 'active')->get();
                foreach ($quiet as $device) {
                    $count = $device->waiting + $device->problems;
                    $where = ['device' => $device->label, 'branch' => $device->branch?->name];
                    $which = match (true) {
                        $where['device'] && $where['branch'] => ':device at :branch',
                        (bool) $where['device'] => ':device',
                        (bool) $where['branch'] => 'A till at :branch',
                        default => 'A till',
                    };
                    $seen = ['when' => Local::dateTime($device->reported_at), 'name' => $device->user?->name];
                    $body = [
                        [$count === 1 ? "{$which} has :count offline sale (:total) that hasn't reached Dokan." : "{$which} has :count offline sales (:total) that haven't reached Dokan.",
                            [...$where, 'count' => $count, 'total' => Local::money((float) $device->waiting_total)]],
                        [$device->user ? 'It was last online :when, signed in as :name.' : 'It was last online :when.', $seen],
                        ['Connect it to the internet and open the till so they are sent.'],
                    ];
                    foreach ($people as $person) {
                        $person->notify(new StoreAlert(
                            kind: 'till_quiet',
                            title: ['A till is holding unsent sales'],
                            body: $body,
                            url: route('admin.dashboard'),
                            email: $person->id === $store->owner_id,
                        ));
                    }
                    $device->forceFill(['alerted_at' => now()])->save();
                    $alerts++;
                }
            });
        });

        $this->info("Warned about {$alerts} quiet ".($alerts === 1 ? 'till' : 'tills').'.');

        return self::SUCCESS;
    }
}
