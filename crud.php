<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Perpustakaan CRUD</title>
<meta name="claude:search" content="Website perpustakaan sederhana untuk mengelola buku dengan konsep CRUD. Pengguna dapat menambah buku baru, melihat daftar buku, mengubah stok atau edisi, dan menghapus buku. Tampilan berupa kartu dan formulir, mirip aplikasi katalog buku.">
<style>
:root{box-sizing:border-box;padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px);--bg:#f6f4ef;--sf:#fff;--tx:#1f2328;--mu:#6b7280;--ac:#2f6f5e;--ac2:#fff;--bd:#e2ded4;--dg:#b42318}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){--bg:#17191a;--sf:#222526;--tx:#ececec;--mu:#9aa0a6;--ac:#5bb5a0;--ac2:#10201c;--bd:#35393b;--dg:#f97066}}
:root[data-theme="dark"]{--bg:#17191a;--sf:#222526;--tx:#ececec;--mu:#9aa0a6;--ac:#5bb5a0;--ac2:#10201c;--bd:#35393b;--dg:#f97066}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--tx);font-family:Georgia,'Times New Roman',serif;line-height:1.4}
main{max-width:720px;margin:0 auto;padding:20px 16px 40px}
h1{margin:0 0 4px;font-size:1.6rem}
.sub{color:var(--mu);margin:0 0 18px;font-family:system-ui,sans-serif;font-size:.9rem}
.card{background:var(--sf);border:1px solid var(--bd);border-radius:12px;padding:14px;margin-bottom:12px}
form{display:grid;grid-template-columns:1fr 1fr;gap:10px}
form .full{grid-column:1/-1}
label{font:600 .78rem system-ui,sans-serif;color:var(--mu);display:block;margin-bottom:3px}
input{width:100%;padding:9px 10px;border:1px solid var(--bd);border-radius:8px;background:var(--bg);color:var(--tx);font:1rem system-ui,sans-serif}
button{font:600 .85rem system-ui,sans-serif;padding:8px 12px;border-radius:8px;border:1px solid var(--bd);background:var(--sf);color:var(--tx);cursor:pointer}
button.p{background:var(--ac);color:var(--ac2);border-color:var(--ac)}
button.d{color:var(--dg)}
.row{display:flex;justify-content:space-between;gap:10px;align-items:flex-start}
.t{font-weight:700;font-size:1.05rem}
.m{color:var(--mu);font:.85rem system-ui,sans-serif}
.stok{font:700 .8rem system-ui,sans-serif;padding:3px 9px;border-radius:99px;background:var(--bg);border:1px solid var(--bd);white-space:nowrap}
.act{display:flex;gap:6px;flex-wrap:wrap;margin-top:10px;align-items:center}
.empty{text-align:center;color:var(--mu);padding:24px;font-family:system-ui,sans-serif}
h2{font-size:1.1rem;margin:18px 0 10px}
</style>
</head>
<body>
<main>
<h1>📚 Perpustakaan</h1>
<p class="sub">Create · Read · Update · Delete data buku</p>

<div class="card">
<form id="f">
<div class="full"><label>Judul Buku</label><input id="judul" required></div>
<div><label>Penulis</label><input id="penulis" required></div>
<div><label>Edisi</label><input id="edisi" placeholder="cth: Edisi 2" required></div>
<div><label>Stok</label><input id="stok" type="number" min="0" value="1" required></div>
<div style="align-self:end"><button class="p" style="width:100%" id="sb">Tambah Buku</button></div>
</form>
</div>

<h2>Daftar Buku (<span id="n">0</span>)</h2>
<input id="q" placeholder="Cari judul / penulis…" style="margin-bottom:12px">
<div id="list"></div>
</main>
<script>
var K='perpus-buku',books=[],editId=null,nid=1;
try{books=JSON.parse(localStorage.getItem(K)||'[]')}catch(e){books=[]}
if(!books.length)books=[{id:1,judul:'Pemrograman Web',penulis:'A. Rahman',edisi:'Edisi 1',stok:5},{id:2,judul:'Basis Data',penulis:'S. Wijaya',edisi:'Edisi 3',stok:2}];
nid=books.reduce(function(m,b){return Math.max(m,b.id)},0)+1;
function save(){try{localStorage.setItem(K,JSON.stringify(books))}catch(e){}}
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function $(i){return document.getElementById(i)}
function render(){
 var q=$('q').value.toLowerCase(),h='';
 var v=books.filter(function(b){return (b.judul+b.penulis).toLowerCase().indexOf(q)>-1});
 $('n').textContent=books.length;
 v.forEach(function(b){
  h+='<div class="card"><div class="row"><div><div class="t">'+esc(b.judul)+'</div><div class="m">'+esc(b.penulis)+' · '+esc(b.edisi)+'</div></div><span class="stok">Stok: '+b.stok+'</span></div>'
  +'<div class="act"><button data-a="min" data-i="'+b.id+'">− Stok</button><button data-a="plus" data-i="'+b.id+'">+ Stok</button><button data-a="edit" data-i="'+b.id+'">Ubah</button><button class="d" data-a="del" data-i="'+b.id+'">Hapus</button></div></div>';
 });
 $('list').innerHTML=h||'<div class="empty">Belum ada buku.</div>';
}
$('f').onsubmit=function(e){
 e.preventDefault();
 var d={judul:$('judul').value.trim(),penulis:$('penulis').value.trim(),edisi:$('edisi').value.trim(),stok:Math.max(0,parseInt($('stok').value)||0)};
 if(editId){books.forEach(function(b){if(b.id===editId)Object.assign(b,d)});editId=null;$('sb').textContent='Tambah Buku'}
 else{d.id=nid++;books.unshift(d)}
 save();$('f').reset();$('stok').value=1;render();
};
$('q').oninput=render;
$('list').onclick=function(e){
 var t=e.target,a=t.getAttribute('data-a');if(!a)return;
 var id=+t.getAttribute('data-i'),b=books.filter(function(x){return x.id===id})[0];
 if(a==='plus')b.stok++;
 else if(a==='min')b.stok=Math.max(0,b.stok-1);
 else if(a==='del'){if(t.getAttribute('data-c')!=='1'){t.textContent='Yakin hapus?';t.setAttribute('data-c','1');return}books=books.filter(function(x){return x.id!==id})}
 else if(a==='edit'){editId=id;$('judul').value=b.judul;$('penulis').value=b.penulis;$('edisi').value=b.edisi;$('stok').value=b.stok;$('sb').textContent='Simpan Perubahan';window.scrollTo(0,0);return}
 save();render();
};
render();
</script>
</body>
</html>
