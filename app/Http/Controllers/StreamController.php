<?php
namespace App\Http\Controllers;

use App\Models\Stream;
use App\Models\Clip;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

class StreamController extends Controller {
    public function index() {
        $streams = Stream::orderBy('created_at','desc')->get();
        return view('streams.index', compact('streams'));
    }

    public function create() {
        return view('streams.create');
    }

    public function store(Request $r) {
        $room = Str::uuid()->toString();
        $stream = Stream::create([
            'title' => $r->title ?: 'Untitled',
            'room' => $room,
            'type' => $r->type ?? 'live',
            'status' => 'ready',
            'scheduled_at' => $r->scheduled_at ?? null
        ]);
        return redirect()->route('stream.show', $room);
    }

    public function show($room) {
        $stream = Stream::where('room', $room)->firstOrFail();
        return view('streams.show', compact('stream'));
    }

    public function uploadClip(Request $r, $room) {
        $stream = Stream::where('room',$room)->firstOrFail();
        $r->validate(['video'=>'required|mimetypes:video/mp4,video/webm|max:512000']);
        $path = $r->file('video')->store('clips','public');
        $clip = Clip::create([
            'stream_id' => $stream->id,
            'title' => $r->title ?: 'Clip',
            'path' => $path
        ]);
        return redirect()->route('stream.show', $room)->with('ok','Clip uploaded');
    }
}
