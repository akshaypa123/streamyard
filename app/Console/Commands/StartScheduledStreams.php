<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Models\Stream;
use Carbon\Carbon;

class StartScheduledStreams extends Command {
    protected $signature = 'streams:start-scheduled';
    protected $description = 'Start scheduled prerecorded streams whose time has come';

    public function handle() {
        $now = Carbon::now();
        $streams = Stream::where('type','prerecorded')
            ->where('status','scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at','<=',$now)
            ->get();

        foreach($streams as $s){
            $s->status = 'live';
            $s->save();
            $this->info("Started {$s->id}");
        }
    }
}
