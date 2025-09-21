<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title>{{ $stream->title }}</title>
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <style>
    body { font-family: system-ui, Arial; padding: 12px; }
    #grid { display: grid; grid-template-columns: repeat(3, 1fr); gap:10px; }
    video { width:100%; background:#000; }
    #controls { margin: 8px 0; }
    #localPreviews { display:flex; gap:8px; }
  </style>
</head>
<body>
<h2>{{ $stream->title }}</h2>
<p>Room: <strong>{{ $stream->room }}</strong></p>

<div id="controls">
  <label>Role:
    <select id="role">
      <option value="host">Host</option>
      <option value="guest">Guest</option>
    </select>
  </label>

  <label>Camera A:
    <select id="cameraA"></select>
  </label>

  <label>Camera B:
    <select id="cameraB"></select>
  </label>

  <button id="btnStart">Start / Join</button>
  <button id="btnStop">Stop</button>
  <button id="btnSwitchToClip">Play selected clip</button>
  <select id="clipsSelect"></select>
</div>

<div id="localPreviews">
  <div>
    <small>Local Camera A</small>
    <video id="localA" autoplay muted playsinline></video>
  </div>
  <div>
    <small>Local Camera B</small>
    <video id="localB" autoplay muted playsinline></video>
  </div>
</div>

<h3>Grid</h3>
<div id="grid">
  <!-- participants' video slots will be appended here -->
</div>

@if($stream->type === 'prerecorded' && $stream->video_path)
  <h4>Pre-recorded stream file</h4>
  <video id="prerecVideo" src="{{ asset('storage/'.$stream->video_path) }}" controls></video>
@endif

<form action="{{ route('stream.uploadClip', $stream->room) }}" method="post" enctype="multipart/form-data">
  @csrf
  <label>Upload clip (mp4/webm): <input type="file" name="video" required></label>
  <input type="text" name="title" placeholder="Clip title">
  <button>Upload</button>
</form>

<script>
    const SIGNALING_SERVER = "ws://localhost:8080";

const SIGNALING_SERVER = "{{ env('SIGNALING_SERVER_WS','ws://localhost:8080') }}";
const ROOM = "{{ $stream->room }}";
const STREAM_ID = "{{ $stream->id }}";
const clips = {!! json_encode($stream->clips()->get()->map(fn($c)=>['id'=>$c->id,'title'=>$c->title,'url'=>asset('storage/'.$c->path)])) !!};

let ws;
let ourId = crypto.randomUUID();
let roleSelect = document.getElementById('role');
let btnStart = document.getElementById('btnStart');
let btnStop = document.getElementById('btnStop');
let cameraASelect = document.getElementById('cameraA');
let cameraBSelect = document.getElementById('cameraB');
let localA = document.getElementById('localA');
let localB = document.getElementById('localB');
let grid = document.getElementById('grid');
let clipsSelect = document.getElementById('clipsSelect');
let btnSwitchToClip = document.getElementById('btnSwitchToClip');

clips.forEach(c=> {
  const opt = document.createElement('option');
  opt.value = c.url; opt.text = c.title;
  clipsSelect.appendChild(opt);
});

let localStreamA = null;
let localStreamB = null;

// map peerId -> RTCPeerConnection
const pcs = {};
// map peerId -> {videoSenders:[], audioSender}
const pcSenders = {};

async function enumerateDevices() {
  const devices = await navigator.mediaDevices.enumerateDevices();
  const cams = devices.filter(d=>d.kind==='videoinput');
  cameraASelect.innerHTML = '';
  cameraBSelect.innerHTML = '';
  cams.forEach(d => {
    const o1 = document.createElement('option'); o1.value = d.deviceId; o1.text = d.label || 'Camera';
    const o2 = o1.cloneNode(true);
    cameraASelect.appendChild(o1); cameraBSelect.appendChild(o2);
  });
}
await enumerateDevices();
navigator.mediaDevices.ondevicechange = enumerateDevices;

btnStart.onclick = async () => {
  if (ws && ws.readyState === WebSocket.OPEN) {
    console.log('already connected');
    return;
  }
  connectSignaling();
  await startLocalPreviews();
};

btnStop.onclick = async () => {
  // stop local tracks
  [localStreamA, localStreamB].forEach(s=> s && s.getTracks().forEach(t=>t.stop()));
  // close pcs
  Object.values(pcs).forEach(pc=>pc.close());
  // close ws
  if (ws) ws.close();
  ws = null;
  grid.innerHTML = '';
};

async function startLocalPreviews() {
  const deviceA = cameraASelect.value;
  const deviceB = cameraBSelect.value;

  if (deviceA) {
    localStreamA = await navigator.mediaDevices.getUserMedia({ video:{ deviceId: { exact: deviceA } }, audio:false });
    localA.srcObject = localStreamA;
  }
  if (deviceB) {
    localStreamB = await navigator.mediaDevices.getUserMedia({ video:{ deviceId: { exact: deviceB } }, audio:false });
    localB.srcObject = localStreamB;
  }
  // if role=guest, we still want to send one camera only by default
}

function connectSignaling() {
  ws = new WebSocket(SIGNALING_SERVER);
  ws.onopen = () => {
    ws.send(JSON.stringify({ type:'join', room:ROOM, clientId:ourId }));
    console.log('joined signaling', ROOM, ourId);
  };

  ws.onmessage = async (ev) => {
    const m = JSON.parse(ev.data);
    if (m.type === 'peer-joined') {
      const newPeerId = m.from;
      // if we are already connected to peer, ignore
      // if we are host or guest, create pc and offer to the new peer
      await createOfferTo(newPeerId);
    }
    if (m.type === 'offer' && m.from) {
      await handleOffer(m.from, m.payload);
    }
    if (m.type === 'answer' && m.from) {
      await handleAnswer(m.from, m.payload);
    }
    if (m.type === 'ice-candidate' && m.from) {
      const pc = pcs[m.from];
      if (pc) {
        try { await pc.addIceCandidate(m.payload); } catch (e) { console.warn(e); }
      }
    }
    if (m.type === 'peer-left') {
      // remove their video(s)
      removePeer(m.from);
    }
    if (m.type === 'control' && m.payload) {
      // handle remote control messages (e.g., 'play-clip', payload.url)
      if (m.payload.cmd === 'play-clip') {
        playRemoteClip(m.payload.url);
      }
    }
  };
}

// create RTCPeerConnection to a specific peer and send offer
async function createOfferTo(peerId) {
  if (pcs[peerId]) return;
  const pc = new RTCPeerConnection({ iceServers:[{urls:'stun:stun.l.google.com:19302'}] });
  pcs[peerId] = pc;
  pcSenders[peerId] = { videoSenders: [], audioSender: null };

  // add local tracks (both cameras) to pc
  if (localStreamA) {
    for (const track of localStreamA.getVideoTracks()) {
      const s = pc.addTrack(track, localStreamA);
      pcSenders[peerId].videoSenders.push(s);
    }
  }
  if (localStreamB) {
    for (const track of localStreamB.getVideoTracks()) {
      const s = pc.addTrack(track, localStreamB);
      pcSenders[peerId].videoSenders.push(s);
    }
  }

  pc.ontrack = (ev) => {
    // create a video element for this incoming track
    const track = ev.track;
    const el = document.createElement('video');
    el.autoplay = true; el.playsInline = true;
    el.controls = false;
    el.dataset.peer = peerId;
    el.dataset.trackId = track.id;
    el.muted = false;
    el.srcObject = new MediaStream([track]);
    const wrapper = document.createElement('div');
    wrapper.appendChild(el);
    grid.appendChild(wrapper);
  };

  pc.onicecandidate = (ev) => {
    if (ev.candidate) {
      ws.send(JSON.stringify({ type:'ice-candidate', room:ROOM, clientId:ourId, target:peerId, payload: ev.candidate }));
    }
  };

  // create offer
  const offer = await pc.createOffer();
  await pc.setLocalDescription(offer);
  ws.send(JSON.stringify({ type:'offer', room:ROOM, clientId:ourId, target:peerId, payload:offer }));
}

// handle incoming offer; create pc & answer
async function handleOffer(from, offer) {
  // create pc if not exist
  if (pcs[from]) pcs[from].close();
  const pc = new RTCPeerConnection({ iceServers:[{urls:'stun:stun.l.google.com:19302'}] });
  pcs[from] = pc;
  pcSenders[from] = { videoSenders: [], audioSender: null };

  pc.ontrack = (ev) => {
    const track = ev.track;
    const el = document.createElement('video');
    el.autoplay = true; el.playsInline = true;
    el.dataset.peer = from; el.dataset.trackId = track.id;
    el.srcObject = new MediaStream([track]);
    grid.appendChild(el);
  };

  pc.onicecandidate = (ev) => {
    if (ev.candidate) {
      ws.send(JSON.stringify({ type:'ice-candidate', room:ROOM, clientId:ourId, target:from, payload: ev.candidate }));
    }
  };

  // add our local tracks (if we have any)
  if (localStreamA) {
    for (const track of localStreamA.getVideoTracks()) pc.addTrack(track, localStreamA);
  }
  if (localStreamB) {
    for (const track of localStreamB.getVideoTracks()) pc.addTrack(track, localStreamB);
  }

  await pc.setRemoteDescription(offer);
  const answer = await pc.createAnswer();
  await pc.setLocalDescription(answer);
  ws.send(JSON.stringify({ type:'answer', room:ROOM, clientId:ourId, target:from, payload: answer }));
}

// handle incoming answer
async function handleAnswer(from, answer) {
  const pc = pcs[from];
  if (!pc) return console.warn('pc not found for', from);
  await pc.setRemoteDescription(answer);
}

function removePeer(peerId) {
  // remove pc
  if (pcs[peerId]) {
    pcs[peerId].close();
    delete pcs[peerId];
  }
  // remove video elements
  document.querySelectorAll(`[data-peer="${peerId}"]`).forEach(el=>el.remove());
}

// Replace outgoing tracks to play a clip for everyone (host action)
async function broadcastPlayClip(url) {
  // tell server to send control message to others (optional). We'll also directly replace local senders so remote gets new tracks.
  // Load video element, capture stream, and replace senders
  const v = document.createElement('video');
  v.src = url; v.muted = true; v.playsInline = true;
  await v.play().catch(()=>{});
  const clipStream = v.captureStream();
  const videoTrack = clipStream.getVideoTracks()[0];

  // replace each pc's video sender with clip track
  for (const peerId of Object.keys(pcs)) {
    const senders = pcSenders[peerId].videoSenders || [];
    if (senders.length) {
      // just replace first sender to show the clip (for simplicity)
      try {
        await senders[0].replaceTrack(videoTrack);
      } catch(e){ console.warn(e); }
    }
  }

  // also notify remote clients via signaling control message so they can optionally do UI changes
  ws.send(JSON.stringify({ type:'control', room:ROOM, clientId:ourId, payload:{ cmd:'play-clip', url } }));
}

// When receiving a control to play clip (from host), client can show the multiplayer clip in a large video element
function playRemoteClip(url) {
  // create a full width video if not already
  let v = document.getElementById('remoteClip');
  if (!v) {
    v = document.createElement('video'); v.id = 'remoteClip';
    v.controls = true; v.autoplay = true; v.style.width = '100%';
    document.body.appendChild(v);
  }
  v.src = url;
  v.play().catch(()=>{});
}

// UI hook
btnSwitchToClip.onclick = async () => {
  const url = clipsSelect.value;
  if (!url) return alert('Select a clip');
  await broadcastPlayClip(url);
};


// simple polling to detect scheduled prerecord "go live"
setInterval(async () => {
  try {
    const r = await fetch(`/api/stream-status/${ROOM}`);
    if (!r.ok) return;
    const data = await r.json();
    if (data.status === 'live' && data.type === 'prerecorded' && data.video_path) {
      // ensure a player exists
      const player = document.getElementById('scheduledPlayer') || (() => {
        const p = document.createElement('video'); p.id='scheduledPlayer'; p.controls=true; p.autoplay=true; p.style.width='100%';
        document.body.appendChild(p); return p;
      })();
      player.src = `/storage/${data.video_path}`;
      player.play().catch(()=>{});
    }
  } catch(e){/*ignore*/ }
}, 1000);

</script>
</body>
</html>
