/* Ishaq Vision service worker.
   - The app page and model manifest: network first, cached copy when offline (updates arrive immediately).
   - Model files, runtime and icons: cache first (they are large and versioned by the manifest).
   So the workshop can keep inspecting when the internet drops. */
const SHELL='iv-shell-v1', MODELS='iv-models-v1';
self.addEventListener('install',e=>{self.skipWaiting();e.waitUntil(caches.open(SHELL).then(c=>c.addAll(['./','index.html','manifest.webmanifest','icons/icon-192.png','model/ishaq-vision.json']).catch(()=>{})))});
self.addEventListener('activate',e=>{e.waitUntil(caches.keys().then(k=>Promise.all(k.filter(n=>![SHELL,MODELS].includes(n)).map(n=>caches.delete(n)))).then(()=>self.clients.claim()))});
self.addEventListener('fetch',e=>{
  const u=new URL(e.request.url);
  if(e.request.method!=='GET'||u.origin!==location.origin||u.pathname.includes('/api/'))return;
  const heavy=/\.(onnx|wasm|mjs)$|\/model\/ort\/|\/icons\//.test(u.pathname);
  if(heavy){
    e.respondWith(caches.open(MODELS).then(async c=>{const hit=await c.match(e.request);if(hit)return hit;const r=await fetch(e.request);if(r.ok)c.put(e.request,r.clone());return r}));
    return;
  }
  e.respondWith(fetch(e.request).then(r=>{if(r.ok){const cp=r.clone();caches.open(SHELL).then(c=>c.put(e.request,cp))}return r}).catch(()=>caches.match(e.request,{ignoreSearch:true}).then(h=>h||caches.match('index.html'))));
});
// when the model manifest changes version, drop old model files
self.addEventListener('message',e=>{if(e.data&&e.data.type==='models-version'){caches.open(MODELS).then(async c=>{const v=await c.match('__ver');const cur=v?await v.text():'';if(cur&&cur!==e.data.v){await caches.delete(MODELS);const n=await caches.open(MODELS);n.put('__ver',new Response(e.data.v))}else if(!cur)c.put('__ver',new Response(e.data.v))})}});
