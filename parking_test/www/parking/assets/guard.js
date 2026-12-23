(() => {
 const form=document.querySelector('#guard-form');if(!form)return;
 const input=document.querySelector('#capture'), plate=document.querySelector('#plate'), raw=document.querySelector('#ocr_raw'), mode=document.querySelector('#ocr_mode'), preview=document.querySelector('#preview'), status=document.querySelector('#ocr-status'), send=document.querySelector('#send');
 let images=[],firstBitmap=null,pending=false,version=0,processing=false,submitting=false;
 const gallery=document.querySelector('#gallery'),take=document.querySelector('#take-photo'),select=document.querySelector('#select-photo'),placeholder=document.querySelector('#photo-placeholder');
 const extras=Array.from(document.querySelectorAll('#extra1,#extra2'));
 const extraGallery=document.querySelector('#extra-gallery'),extraTake=document.querySelector('#extra-take'),extraSelect=document.querySelector('#extra-select'),extraPreview=document.querySelector('#extra-preview'),extraStatus=document.querySelector('#extra-status'),extraRemove=document.querySelector('#extra-remove');
 let primary=null,evidence=null,additional=null,ocrEngine='none',ocrOutcome='none',ocrCandidate='';
 const evidenceTake=document.querySelector('#evidence-take'),evidenceSelect=document.querySelector('#evidence-select'),evidenceGallery=document.querySelector('#evidence-gallery'),evidencePreview=document.querySelector('#evidence-preview'),evidencePlaceholder=document.querySelector('#evidence-placeholder'),photoStatus=document.querySelector('#photo-status');
 evidenceTake.addEventListener('click',()=>{if(!pending&&!processing&&!submitting){extras[0].value='';extras[0].click();}});
 evidenceSelect.addEventListener('click',()=>{if(!pending&&!processing&&!submitting){evidenceGallery.value='';evidenceGallery.click();}});

 // OCR is performed on the original decoded bitmap, not the compressed evidence.
 const frame=document.querySelector('#ocr-frame');
 const ocrEnabled=status.dataset.enabled==='1',cloudOCR=status.dataset.cloud==='1';
 function dimensions(im){return {w:im.naturalWidth||im.width,h:im.naturalHeight||im.height};}
 function rectAt(cx,cy,frac,ratio=3.8){
  const {w,h}=dimensions(firstBitmap);const rw=Math.min(w,Math.max(1,w*frac)),rh=Math.min(h,rw/ratio);
  return {x:Math.max(0,Math.min(w-rw,cx*w-rw/2)),y:Math.max(0,Math.min(h-rh,cy*h-rh/2)),w:rw,h:rh};
 }
 function cropCanvas(im,r,enhance=true){
  const c=document.createElement('canvas');
  const factor=Math.min(1200/r.w,Math.max(1,850/r.w));const w=Math.max(1,Math.round(r.w*factor)),h=Math.max(1,Math.round(r.h*factor)),pad=24;
  c.width=w+2*pad;c.height=h+2*pad;const g=c.getContext('2d',{willReadFrequently:true});
  g.fillStyle='white';g.fillRect(0,0,c.width,c.height);g.imageSmoothingQuality='high';g.drawImage(im,r.x,r.y,r.w,r.h,pad,pad,w,h);
  if(enhance){
   const img=g.getImageData(pad,pad,w,h),a=img.data,hist=new Uint32Array(256);
   for(let i=0;i<a.length;i+=4){const v=Math.round(.299*a[i]+.587*a[i+1]+.114*a[i+2]);a[i]=a[i+1]=a[i+2]=v;hist[v]++;}
   const cut=w*h*.04;let lo=0,hi=255,sum=0;
   while(lo<255&&(sum+=hist[lo])<cut)lo++;
   sum=0;while(hi>0&&(sum+=hist[hi])<cut)hi--;
   if(hi-lo>20)for(let i=0;i<a.length;i+=4){const v=Math.max(0,Math.min(255,(a[i]-lo)*255/(hi-lo)));a[i]=a[i+1]=a[i+2]=v;}
   g.putImageData(img,pad,pad);
  }
  return c;
 }
 // Rank horizontal bright, high-contrast regions as possible plates. This is a
 // lightweight heuristic, not a trained vehicle or plate detector.
 function proposals(im){
  const c=canvasOf(im,640),w=c.width,h=c.height,d=c.getContext('2d',{willReadFrequently:true}).getImageData(0,0,w,h).data;
  const l=new Uint8Array(w*h);for(let i=0;i<l.length;i++)l[i]=Math.round(.299*d[i*4]+.587*d[i*4+1]+.114*d[i*4+2]);
  const stride=w+1,edge=new Float64Array(stride*(h+1)),bright=new Float64Array(edge.length);
  for(let y=0;y<h;y++){let se=0,sb=0;for(let x=0;x<w;x++){const j=y*w+x;se+=x?Math.max(0,Math.abs(l[j]-l[j-1])-20):0;sb+=l[j]>145?1:0;const i=(y+1)*stride+x+1;edge[i]=edge[i-stride]+se;bright[i]=bright[i-stride]+sb;}}
  const total=(a,x,y,rw,rh)=>a[(y+rh)*stride+x+rw]-a[y*stride+x+rw]-a[(y+rh)*stride+x]+a[y*stride+x];
  const ranked=[];
  for(const frac of [.12,.17,.23,.32,.45])for(const ratio of [4.1,3.1]){
   const rw=Math.max(24,Math.round(w*frac)),rh=Math.max(10,Math.round(rw/ratio));if(rw>=w||rh>=h)continue;
   for(let y=Math.round(h*.14);y+rh<=h;y+=Math.max(3,Math.floor(rh/3)))for(let x=0;x+rw<=w;x+=Math.max(4,Math.floor(rw/7))){
    const n=rw*rh,b=total(bright,x,y,rw,rh)/n,ed=total(edge,x,y,rw,rh)/n;
    if(b<.16||b>.94)continue;
    const cx=(x+rw/2)/w,cy=(y+rh/2)/h;
    const score=ed*(.45+.55*Math.min(1,b*2))*(1-.45*Math.abs(cx-.5))*(1-.25*Math.abs(cy-.55));
    ranked.push({cx,cy,frac:frac*1.18,ratio:ratio*.88,score});
   }
  }
  ranked.sort((a,b)=>b.score-a.score);const chosen=[];
  for(const v of ranked){if(chosen.some(q=>Math.abs(q.cx-v.cx)<Math.max(q.frac,v.frac)*.45&&Math.abs(q.cy-v.cy)<.07))continue;chosen.push(v);if(chosen.length===3)break;}
  return chosen.map(v=>rectAt(v.cx,v.cy,v.frac,v.ratio));
 }
 // Keep legitimate Hangul, never guess a missing character or digit.
 function plateCandidates(txt){
  const result=new Set();
  for(const line of String(txt||'').normalize('NFKC').split(/\r?\n/)){
   const s=line.replace(/\s|[-·.]/g,'');
   const re=/(?<![0-9A-Za-z|])(?:서울|부산|대구|인천|광주|대전|울산|세종|경기|강원|충북|충남|전북|전남|경북|경남|제주)?[0-9]{2,3}[가-힣][0-9]{4}(?![0-9A-Za-z|])/g;
   for(const m of s.matchAll(re))result.add(m[0]);
  }
  const joined=String(txt||'').normalize('NFKC').replace(/[\s\-·.]/g,'');
  if(!result.size&&/^(?:서울|부산|대구|인천|광주|대전|울산|세종|경기|강원|충북|충남|전북|전남|경북|경남|제주)?[0-9]{2,3}[가-힣][0-9]{4}$/.test(joined))result.add(joined);
  return [...result];
 }

 function refreshButtons(){send.disabled=processing||submitting||pending||!evidence||images.length<2||!plate.value.trim();take.disabled=submitting||pending||processing;select.disabled=take.disabled;gallery.disabled=take.disabled;input.disabled=take.disabled;extras.forEach(el=>el.disabled=take.disabled);evidenceTake.disabled=take.disabled;evidenceSelect.disabled=take.disabled;evidenceGallery.disabled=take.disabled;extraTake.disabled=take.disabled;extraSelect.disabled=take.disabled;extraGallery.disabled=take.disabled;extraRemove.disabled=take.disabled;}
 function showStatus(message){status.hidden=false;status.textContent=message;}
 // Native capture keeps the successful mobile camera behavior. Gallery has no capture hint.
 take.addEventListener('click',()=>{if(!submitting&&!pending&&!processing){input.value='';input.click();}});
 select.addEventListener('click',()=>{if(!submitting&&!pending&&!processing){gallery.value='';gallery.click();}});
 function choosePrimary(el){
  if(submitting||pending||processing||!el.files.length)return; // cancelling a picker keeps the previous in-memory photo
  primary=el.files[0];(el===input?gallery:input).value='';
  // A newly selected plate photo must not inherit the previous registration number.
  plate.value='';
  take.textContent='📷 번호판 다시 촬영';onFiles(true);lookup();
 }
 input.addEventListener('change',()=>choosePrimary(input));
 gallery.addEventListener('change',()=>choosePrimary(gallery));
 function chooseEvidence(el){
  if(submitting||pending||processing||!el.files.length)return; // cancelled picker preserves the current evidence
  evidence=el.files[0];(el===extras[0]?evidenceGallery:extras[0]).value='';
  onFiles(false); // never rerun number-plate OCR
 }
 extras[0].addEventListener('change',()=>chooseEvidence(extras[0]));
 evidenceGallery.addEventListener('change',()=>chooseEvidence(evidenceGallery));
 extraTake.addEventListener('click',()=>{if(!submitting&&!pending&&!processing){extras[1].value='';extras[1].click();}});
 extraSelect.addEventListener('click',()=>{if(!submitting&&!pending&&!processing){extraGallery.value='';extraGallery.click();}});
 function chooseAdditional(el){
  if(submitting||pending||processing||!el.files.length)return; // cancelled picker preserves the existing extra photo
  additional=el.files[0];(el===extras[1]?extraGallery:extras[1]).value='';
  extraStatus.textContent='추가사진 선택됨 · '+additional.name;
  extraPreview.hidden=true;extraPreview.removeAttribute('src');extraRemove.hidden=false;
  onFiles(false); // optional evidence must not invoke OCR
 }
 extras[1].addEventListener('change',()=>chooseAdditional(extras[1]));
 extraGallery.addEventListener('change',()=>chooseAdditional(extraGallery));
 extraRemove.addEventListener('click',()=>{
  if(submitting||pending||processing||!additional)return;
  additional=null;extras[1].value='';extraGallery.value='';
  extraPreview.hidden=true;extraPreview.removeAttribute('src');extraRemove.hidden=true;
  extraStatus.textContent='추가 증거사진은 1장까지 등록할 수 있습니다.';
  onFiles(false);
 });
 const normalize=s=>s.replace(/[\s\-]/g,'');
 const pick=s=>normalize(s).match(/[가-힣]{0,4}\d{1,3}[가-힣]\d{4}/)?.[0]||'';
 async function bitmap(file){
  try{return await createImageBitmap(file,{imageOrientation:'from-image'});}catch{const im=new Image();const url=URL.createObjectURL(file);try{im.src=url;await im.decode();return im;}finally{URL.revokeObjectURL(url);}}
 }
 function canvasOf(im,max){const w=im.naturalWidth||im.width,h=im.naturalHeight||im.height,scale=Math.min(1,max/Math.max(w,h)),c=document.createElement('canvas');c.width=Math.max(1,Math.round(w*scale));c.height=Math.max(1,Math.round(h*scale));const ctx=c.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,c.width,c.height);ctx.drawImage(im,0,0,c.width,c.height);return c;}
 function blob(c,type,quality){return new Promise(resolve=>c.toBlob(resolve,type,quality));}
 async function compress(im){const c=canvasOf(im,1600);let b;for(const q of [.84,.78,.72]){b=await blob(c,'image/webp',q);if(!b||b.type!=='image/webp')b=await blob(c,'image/jpeg',q);if(b&&b.size<=250000)break;}if(!b)throw Error('압축 실패');return b;}
 async function onFiles(primaryChanged){
  const ver=++version;processing=true;images=[];photoStatus.textContent='사진 처리 중…';
  if(primaryChanged){frame.hidden=true;firstBitmap?.close?.();firstBitmap=null;raw.value='';mode.value='manual';ocrEngine='none';ocrOutcome='none';ocrCandidate='';preview.hidden=true;preview.removeAttribute('src');placeholder.hidden=false;showStatus('번호판 사진 처리 중…');}
  refreshButtons();
  const files=primary?[primary,...(evidence?[evidence]:[]),...(evidence&&additional?[additional]:[])]:[];
  if(!files.length||files.length>3){processing=false;photoStatus.textContent='번호판 사진을 먼저 촬영하세요.';refreshButtons();return;}
  try{
   for(let i=0;i<files.length;i++){
    const im=i===0&&firstBitmap?firstBitmap:await bitmap(files[i]);if(ver!==version){if(im!==firstBitmap)im.close?.();return;}
    if(i===0){firstBitmap=im;const c=canvasOf(im,960);preview.src=c.toDataURL('image/jpeg',.8);preview.hidden=false;frame.hidden=false;placeholder.hidden=true;}
    if(i===1){evidencePreview.src=canvasOf(im,960).toDataURL('image/jpeg',.8);evidencePreview.hidden=false;evidencePlaceholder.hidden=true;evidenceTake.textContent='📷 다시 촬영';}
    const b=await compress(im);if(ver!==version){if(i!==0)im.close?.();return;}images.push(b);if(i===2){extraPreview.src=canvasOf(im,640).toDataURL('image/jpeg',.8);extraPreview.hidden=false;}if(i!==0)im.close?.();
   }
   photoStatus.textContent='사진 '+images.length+'장 · 압축 '+Math.round(images.reduce((n,b)=>n+b.size,0)/1000)+'KB'+(evidence?' · 필수사진 준비 완료':' · 위반현장 사진을 추가하세요.');
   processing=false;
   if(primaryChanged&&ocrEnabled){await runOCR();}
   else {if(primaryChanged)showStatus('차량번호를 직접 입력하고 실제 번호판과 대조하세요.');refreshButtons();}
  }catch(e){if(ver===version){images=[];processing=false;photoStatus.textContent='사진 처리 실패. JPEG로 다시 촬영하세요.';if(primaryChanged)showStatus('번호판 사진 처리 실패 — 다시 촬영하거나 사진을 선택하세요.');refreshButtons();}}
 }
 async function loadOCR(){if(window.Tesseract)return;await new Promise((resolve,reject)=>{const script=document.createElement('script');script.src='https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js';script.onload=resolve;script.onerror=reject;document.head.append(script);setTimeout(()=>reject(Error('OCR load timeout')),20000);});}
 async function runOCR(){
  if(!ocrEnabled)return;
  if(cloudOCR)return runCloudOCR();
  if(!firstBitmap||pending||processing||submitting)return;
  const ver=version,im=firstBitmap,replaceAutomatic=mode.value==='auto';ocrEngine='local';ocrOutcome='pending';ocrCandidate='';raw.value='';mode.value='manual';pending=true;refreshButtons();
  status.textContent='번호판 확대 및 OCR 모델 준비 중… 직접 입력도 가능합니다.';
  let worker,logs=[],match=null;
  try{
   // Capture the crop canvases before awaiting model loading; retakes invalidate the version.
   let regions=[];
   try{regions=proposals(im);}catch{}
   const jobs=regions.map(r=>({canvas:cropCanvas(im,r,true),psm:'7',crop:true}));jobs.unshift({canvas:canvasOf(im,2200),psm:'7',crop:false});
   {
    jobs.push({canvas:cropCanvas(im,rectAt(.5,.53,.72,2.6),true),psm:'11',crop:true});
    jobs.push({canvas:canvasOf(im,2400),psm:'11',crop:false});
   }
   await loadOCR();worker=await Tesseract.createWorker('kor+eng',1);
   for(let i=0;i<jobs.length;i++){
    if(ver!==version)return;
    status.textContent='번호판 인식 중 ('+(i+1)+'/'+jobs.length+')… 직접 입력도 가능합니다.';
    const j=jobs[i];await worker.setParameters({tessedit_pageseg_mode:j.psm});
    const r=await worker.recognize(j.canvas);if(ver!==version)return;
    const t=r.data.text||'',candidates=plateCandidates(t);logs.push(t);
    if(candidates.length===1){
     const confidence=Number(r.data.confidence)||0;
     // Stop only after a clear candidate; results are suggestions and always require human verification.
     if(!match||confidence>match.confidence)match={plate:candidates[0],confidence,job:j};
     if(confidence>=75)break;
    }
   }
   if(ver!==version)return;raw.value=logs.join(' | ').slice(0,500);
   if(match){
    ocrOutcome='ok';ocrCandidate=match.plate;
    if(!plate.value||replaceAutomatic)plate.value=match.plate;
    mode.value=normalize(plate.value)===match.plate?'auto':'corrected';
    showStatus(normalize(plate.value)===match.plate?'인식 완료 — 실제 번호판과 대조하고 틀리면 직접 수정하세요.':'OCR 후보 '+match.plate+' — 직접 입력한 번호를 유지했습니다. 실제 번호판과 대조하세요.');lookup();
   }else{
    ocrOutcome='miss';mode.value='manual';status.textContent='번호판을 인식하지 못했습니다. 직접 입력하거나 번호판만 가까이 다시 촬영하세요.';
   }
  }catch(e){if(ver===version){ocrOutcome='error';status.textContent='무료 OCR 실행 불가 — 네트워크 확인 또는 직접 입력하세요.';}}
  finally{if(worker)await worker.terminate().catch(()=>{});pending=false;refreshButtons();}
 }

 // Positional corrections are suggestions only. Never invent a Hangul character.
 function inferredCandidates(txt){
  const result=new Set(),map={O:'0',o:'0',I:'1',i:'1',l:'1','|':'1',Z:'2',z:'2',S:'5',s:'5',B:'8'};
  for(const row of String(txt||'').normalize('NFKC').split(/\r?\n/)){
   const compact=row.replace(/[\s\-·.]/g,'');
   const re=/(?<![0-9A-Za-z|])([0-9OoIil|ZzSsB]{2,3})([가-힣])([0-9OoIil|ZzSsB]{4})(?![0-9A-Za-z|])/g;
   for(const m of compact.matchAll(re)){const conv=t=>Array.from(t,c=>map[c]??c).join('');const candidate=conv(m[1])+m[2]+conv(m[3]);if(candidate!==m[0])result.add(candidate);}
  }
  return [...result];
 }
 async function runCloudOCR(){
  if(!firstBitmap||pending||processing||submitting)return;
  const ver=version,replaceAutomatic=mode.value==='auto';ocrEngine='clova';ocrOutcome='pending';ocrCandidate='';raw.value='';mode.value='manual';pending=true;refreshButtons();
  showStatus('번호판 자동 인식 중… 직접 입력도 가능합니다.');
  const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),35000);
  try{
   const canvas=canvasOf(firstBitmap,1800);
   const b=await blob(canvas,'image/jpeg',.9);if(ver!==version)return;
   if(!b||b.size>2*1024*1024)throw Error('OCR 이미지 용량을 확인하세요.');
   const fd=new FormData();fd.append('csrf',form.elements.namedItem('csrf').value);fd.append('image',b,'plate.jpg');
   const response=await fetch('ocr.php',{method:'POST',body:fd,credentials:'same-origin',signal:controller.signal});
   const json=await response.json();if(ver!==version)return;if(!response.ok||!json.ok)throw Error(json.error||'OCR 요청 실패');
   const txt=String(json.text||'');raw.value=txt.slice(0,500);
   const exact=plateCandidates(txt),inferred=inferredCandidates(txt);
   let chosen='',corrected=false;
   if(exact.length===1&&!inferred.some(x=>x!==exact[0]))chosen=exact[0];
   else if(!exact.length&&inferred.length===1){
    // A unique inferred candidate is a suggestion, never a confirmed number.
    chosen=inferred[0];corrected=true;
   }
   if(chosen){
    ocrOutcome='ok';ocrCandidate=chosen;
    if(!plate.value||replaceAutomatic)plate.value=chosen;
    mode.value=corrected||normalize(plate.value)!==chosen?'corrected':'auto';
    showStatus(normalize(plate.value)!==chosen?'OCR 후보 '+chosen+' — 직접 입력한 번호를 유지했습니다. 실제 번호판과 대조하세요.':(corrected?'보정 후보 자동 입력 — 실제 번호판과 반드시 대조하고 틀리면 수정하세요.':'인식 완료 — 실제 번호판과 대조하고 틀리면 직접 수정하세요.'));lookup();
   }else{
    ocrOutcome='miss';mode.value='manual';
    status.textContent='번호판을 인식하지 못했습니다. 직접 입력하거나 번호판만 가까이 다시 촬영하세요.';
   }
  }catch(e){if(ver===version){ocrOutcome='error';showStatus((e.name==='AbortError'?'번호판 인식 응답 시간 초과':'번호판 인식 실패')+' — 직접 입력하거나 다시 촬영하세요.');}}
  finally{clearTimeout(timeout);pending=false;refreshButtons();}
 }
 let lookupTimer;
 function lookup(){clearTimeout(lookupTimer);const value=normalize(plate.value);const el=document.querySelector('#vehicle-status');if(!pick(value)){el.hidden=true;return;}lookupTimer=setTimeout(async()=>{try{const r=await fetch('index.php?p=lookup&plate='+encodeURIComponent(value),{credentials:'same-origin'});const j=await r.json();if(normalize(plate.value)!==value||!j.ok)return;el.hidden=false;el.textContent=(j.registered?'등록차량':'미등록차량 (알림톡 미발송)')+' · 최근 '+j.days+'일 '+j.count+'회 → 이번 포함 '+(j.count+1)+'회 / '+j.threshold+'회'+(j.exempt?' · 단속예외차량':'');}catch{}},250);}
 plate.addEventListener('input',()=>{mode.value=ocrOutcome==='ok'&&ocrCandidate?'corrected':'manual';if(ocrOutcome==='ok')showStatus('직접 수정한 차량번호를 실제 번호판과 다시 확인하세요.');lookup();refreshButtons();});
 form.addEventListener('submit',async ev=>{
  ev.preventDefault();if(processing||submitting||pending)return;if(!evidence||images.length<2){alert('번호판 사진과 위반현장 사진을 모두 촬영하세요.');return;}if(!plate.value.trim()){plate.focus();return;}
  if(!confirm('차량번호 '+plate.value+' / 위반유형 '+form.elements.namedItem('type').selectedOptions[0].text+'\n차량번호와 위반내용을 확인했습니다. 단속을 등록할까요?'))return;
  submitting=true;refreshButtons();const fd=new FormData(form);fd.set('ocr_raw','[PARKOCR:'+ocrEngine+':'+ocrOutcome+'] '+raw.value.slice(0,450));fd.delete('capture[]');images.forEach((b,i)=>fd.append('photos[]',b,'photo-'+i+(b.type==='image/webp'?'.webp':'.jpg')));
  try{const res=await fetch('index.php?p=guard',{method:'POST',body:fd,credentials:'same-origin',headers:{'X-Parking-Json':'1'}});const data=await res.json();if(!res.ok||!data.ok)throw Error(data.error||'등록 실패');location.href='index.php?p=detail&id='+data.id;}catch(e){status.textContent=e.message+' (재시도 가능)';submitting=false;refreshButtons();}
 });
})();
