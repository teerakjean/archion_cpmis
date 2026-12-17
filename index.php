<?php
$year = date("Y");
// Add real client feedback here; the testimonial section stays hidden while this list is empty.
// Example: ["quote"=>"...", "name"=>"Jane Cruz", "role"=>"Project Manager, Company"]
$testimonials = [];
// Collaborators shown in a compact, separate logo section. Replace with real partners; set "logo" to an image path (e.g. "img/acme.svg") to show a logo instead of a text mark.
$collaborators = [
    ["name"=>"Northbridge Builders","logo"=>"","photo"=>"https://images.unsplash.com/photo-1504307651254-35680f356dfd?auto=format&fit=crop&w=240&h=160&q=80"],
    ["name"=>"Meridian Steel","logo"=>"","photo"=>"https://images.unsplash.com/photo-1518005020951-eccb494ad742?auto=format&fit=crop&w=240&h=160&q=80"],
    ["name"=>"Apex Concrete","logo"=>"","photo"=>"https://images.unsplash.com/photo-1503387762-592deb58ef4e?auto=format&fit=crop&w=240&h=160&q=80"],
    ["name"=>"Harborline Logistics","logo"=>"","photo"=>"https://images.unsplash.com/photo-1586528116311-ad8dd3c8310d?auto=format&fit=crop&w=240&h=160&q=80"],
    ["name"=>"Summit Engineering","logo"=>"","photo"=>"https://images.unsplash.com/photo-1581094288338-2314dddb7ece?auto=format&fit=crop&w=240&h=160&q=80"],
    ["name"=>"Cedar Architects","logo"=>"","photo"=>"https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=240&h=160&q=80"],
];
$contactEmail = "admin@cpmis.local"; // change to your administrator or support address
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ARCHION | Construction Work Information Management System</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--lime:#C6E86B;--lime-d:#B3D84F;--forest:#0F2019;--forest-2:#16302A;--ink:#111;--grey:#EDEDEC;--paper:#F6F6F4;--white:#fff;--muted:#5d6560;--font:'Manrope',system-ui,sans-serif}
*{margin:0;padding:0;box-sizing:border-box}
html{scroll-behavior:smooth}
body{font-family:var(--font);background:var(--paper);color:var(--ink);line-height:1.6;overflow-x:hidden}
a{color:inherit;text-decoration:none}
button,input{font-family:inherit}
img{display:block;max-width:100%}
:focus-visible{outline:3px solid var(--lime-d);outline-offset:2px}
.container{width:min(1560px,92%);margin:0 auto}
h1,h2,h3{letter-spacing:-.03em;line-height:1.08;font-weight:700}
h1{font-size:clamp(2.6rem,6vw,4.4rem)}
h2{font-size:clamp(2rem,4vw,3rem)}
.lead{color:var(--muted);max-width:52ch}

/* buttons */
.btn{display:inline-flex;align-items:center;gap:10px;background:var(--lime);color:var(--ink);font-weight:600;font-size:.9rem;padding:12px 20px;border-radius:8px;transition:background .2s}
.btn:hover{background:var(--lime-d)}
.btn svg{width:16px;height:16px}
.pill{display:inline-flex;align-items:center;gap:10px;background:var(--lime);border-radius:999px;padding:8px 18px 8px 8px;font-weight:700;font-size:.85rem}
.pill i{width:28px;height:28px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-style:normal}

/* header */
header{position:sticky;top:0;z-index:50;background:rgba(255,255,255,.95);backdrop-filter:blur(10px);border-bottom:1px solid #eee}
.navbar{height:72px;display:flex;align-items:center;justify-content:space-between;gap:24px}
.logo{display:flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;letter-spacing:-.02em}
.logo b{width:30px;height:30px;background:var(--forest);color:var(--lime);display:grid;place-items:center;font-size:1rem;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,35% 0)}
.nav-links{display:flex;gap:28px;font-size:.88rem;font-weight:600}
.nav-links a:hover{color:var(--muted)}
.menu-toggle{display:none;background:none;border:0;font-size:1.6rem;cursor:pointer}

/* hero */
.hero{background:#fff;overflow:hidden;position:relative}
.hero-main{position:relative}
.hero-grid{display:flex;align-items:center;min-height:max(620px,calc(100vh - 138px));position:relative;z-index:2}
.wide{width:min(1560px,92%)}
.hero h1{font-size:clamp(2.6rem,5vw,4.8rem)}
.hero-copy{width:min(680px,calc(48vw - 4vw));padding:56px 0}
.hero-copy .lead{max-width:58ch;margin:22px 0 32px;font-size:.98rem}
.email-form{display:flex;max-width:460px;background:var(--paper);border:1px solid #eaeae6;border-radius:12px;padding:6px}
.email-form input{flex:1;min-width:0;border:0;background:none;padding:0 14px;font-size:.9rem}
.email-form input:focus{outline:none}
.hero-img{position:absolute;top:0;bottom:0;right:0;width:52vw;z-index:1}
.hero-img img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;clip-path:polygon(14% 0,100% 0,100% 100%,0 100%)}
.hero-img::before{content:"";position:absolute;inset:0;z-index:1;background:var(--lime);clip-path:polygon(14% 0,15.6% 0,1.6% 100%,0 100%)}
.float{position:absolute;z-index:2;background:#fff;color:var(--ink);box-shadow:0 14px 40px rgba(15,32,25,.22);border-radius:10px;padding:14px 16px;font-size:.8rem}
.float small{display:block;color:var(--muted);font-size:.74rem}
.float strong{display:block;font-size:.86rem;line-height:1.35}
.float .tag{margin-top:0}
.f-req{left:9%;bottom:48px;width:280px;display:grid;gap:8px}
.f-req .row{display:flex;justify-content:space-between;align-items:center;gap:10px}
.f-log{right:5%;top:96px;display:flex;gap:12px;align-items:center}
.f-log i{width:32px;height:32px;border-radius:50%;background:var(--forest);color:var(--lime);display:grid;place-items:center;flex:none}
.f-log svg{width:16px;height:16px}
.trust{border-top:1px solid #eee;padding:20px 0;background:#fff;position:relative;z-index:3}
.trust .container{display:flex;align-items:center;gap:36px;flex-wrap:wrap}
.trust small{color:var(--muted);font-size:.8rem}
.trust a,.trust .note{display:inline-flex;align-items:center;gap:8px;font-weight:700}
.trust a:hover{color:var(--muted)}
.trust .note{margin-left:auto;font-weight:600;font-size:.82rem;color:var(--muted)}
.trust svg{width:20px;height:20px}
.trust .note svg{color:var(--forest)}

/* projects */
.sec{padding:120px 0;position:relative;overflow:hidden}
.sec-head{text-align:center;margin-bottom:48px}
.sec-head .lead{margin:14px auto 0}
.cards{display:grid;grid-template-columns:1.5fr 1fr 1fr;gap:12px}
.card{min-height:300px;padding:24px;display:flex;flex-direction:column;justify-content:space-between;position:relative;overflow:hidden}
.card h3{font-size:1.2rem;text-decoration:underline;text-underline-offset:5px;text-decoration-thickness:1px;max-width:14ch}
.card strong{display:block;font-size:.9rem}
.card p{font-size:.82rem;opacity:.75;max-width:26ch}
.card-a{background:#fff;display:grid;grid-template-columns:1fr 1fr;padding:0;gap:0}
.card-a .txt{padding:24px;display:flex;flex-direction:column;justify-content:space-between}
.card-a img{width:100%;height:100%;object-fit:cover;clip-path:polygon(28% 0,100% 0,100% 100%,0 100%)}
.rule{height:3px;width:110px;background:linear-gradient(90deg,var(--ink) 40%,#ccc 40% 70%,var(--lime) 70%);margin:16px 0}
.card-b{background:var(--lime)}
.card-c{background:#1c1c1c;color:#fff}
.card-b::after,.card-c::after{content:"";position:absolute;right:30px;top:60px;width:70px;height:110px;background:rgba(255,255,255,.12);clip-path:polygon(40% 0,100% 0,60% 45%,100% 45%,20% 100%,40% 55%,0 55%)}

/* statement + stats */
.statement{background:var(--grey);position:relative;overflow:hidden}
.statement::before{content:"";position:absolute;left:-40px;top:70px;width:260px;height:110px;background:rgba(0,0,0,.05);transform:skewX(-35deg)}
.statement-in{padding-left:min(14vw,160px);position:relative}
.statement .lead{margin:22px 0 28px;font-size:.95rem}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:24px;margin-top:70px;padding-top:28px;border-top:1px solid #d8d8d4}
.stats b{display:block;font-size:2rem;font-weight:600;letter-spacing:-.02em;border-bottom:1px solid var(--ink);width:max-content;padding-bottom:2px}
.stats strong{display:block;font-size:.88rem;margin-top:10px}
.stats span{font-size:.78rem;color:var(--muted)}

/* dark: who it's for + dashboard */
.dark{background:var(--forest);color:#fff}
.dark .lead{color:#a9b5ae}
.dark-grid{display:grid;grid-template-columns:1fr 1.1fr;gap:56px;align-items:start}
.role-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:28px 0 20px}
.role-tab{background:transparent;color:#fff;border:1px solid #3a5148;border-radius:8px;padding:9px 14px;font-weight:600;font-size:.88rem;cursor:pointer}
.role-tab.active{background:var(--lime);color:var(--ink);border-color:var(--lime)}
.perm-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px 24px}
.perm{display:flex;gap:10px;align-items:center;font-size:.9rem;color:#dfe6e1}
.perm svg{width:16px;height:16px;color:var(--lime);flex:none}
.dash{background:#fff;color:var(--ink);padding:18px;display:grid;gap:14px;clip-path:polygon(0 0,100% 0,100% 94%,94% 100%,0 100%)}
.dash-title{font-size:.8rem;font-weight:700;display:flex;gap:6px;align-items:center}
.dash-title i{width:9px;height:9px;border-radius:50%;background:#ddd}
.dash-title span{margin-left:8px}
.d-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
.d-stat{background:var(--paper);padding:12px}
.d-stat small{display:block;font-size:.72rem;color:var(--muted)}
.d-stat strong{font-size:1.5rem}
.d-row{display:grid;grid-template-columns:1.4fr 1fr;gap:8px}
.d-panel{background:var(--paper);padding:12px}
.d-panel h4{font-size:.74rem;color:var(--muted);font-weight:600;margin-bottom:8px}
.bars{display:flex;align-items:flex-end;gap:6px;height:74px}
.bars i{flex:1;background:var(--forest);display:block}
.bars i:last-child{background:var(--lime-d)}
.days{display:flex;gap:6px;font-size:.65rem;color:var(--muted);margin-top:4px}
.days span{flex:1;text-align:center}
.donut{width:84px;height:84px;border-radius:50%;margin:0 auto;display:grid;place-items:center}
.donut b{width:62px;height:62px;border-radius:50%;background:var(--paper);display:grid;place-items:center;font-size:.9rem}
.prog{margin-top:8px;font-size:.78rem}
.prog div:first-child{display:flex;justify-content:space-between;margin-bottom:4px}
.prog div+div{height:6px;background:#ddd}
.prog i{display:block;height:100%;background:var(--forest)}

/* workflow */
.steps{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;counter-reset:s}
.step{background:#fff;padding:26px 22px;min-height:190px;display:flex;flex-direction:column;justify-content:space-between}
.step::before{counter-increment:s;content:counter(s);font-size:2.4rem;font-weight:300;letter-spacing:-.04em}
.step:nth-child(2){background:var(--lime)}
.step:nth-child(4){background:#1c1c1c;color:#fff}
.step h3{font-size:1.15rem}
.step p{font-size:.85rem;opacity:.7}

/* CTA */
.cta{position:relative;background:#222;color:#fff;text-align:center;padding:110px 0;overflow:hidden}
.cta img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;filter:grayscale(1) brightness(.55)}
.cta .container{position:relative}
.cta p{font-size:.85rem;display:inline-block;background:rgba(255,255,255,.12);padding:3px 12px;margin-bottom:16px}
.cta .email-form{margin:32px auto 0;background:#fff}

/* footer */
footer{background:var(--forest);color:#fff;padding:64px 0 28px}
.foot{display:grid;grid-template-columns:1.4fr 1fr 1fr 1fr;gap:32px}
.foot h4{font-size:.9rem;margin-bottom:14px}
.foot a{display:block;font-size:.82rem;color:#b7c2bb;margin-bottom:9px}
.foot a:hover{color:var(--lime)}
.foot p{font-size:.85rem;color:#b7c2bb;margin-top:16px;max-width:26ch}
.copy{text-align:center;font-size:.78rem;color:#b7c2bb;margin-top:56px;padding-top:24px;border-top:1px solid #243a31}
.logo.light{color:#fff}

.strip{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}
.strip img{width:100%;aspect-ratio:4/3;object-fit:cover;clip-path:polygon(0 8%,100% 0,100% 100%,0 100%)}
.strip figcaption{font-size:.88rem;font-weight:600;margin-top:10px}
.tag{display:inline-block;font-size:.72rem;font-weight:700;padding:3px 10px;border-radius:999px;margin-top:14px}
.t-pend{background:#F6E3BC;color:#7a5410}.t-ok{background:#cfeadb;color:#1a5c3f}.t-no{background:#f3d3d0;color:#8a2a22}
.step:nth-child(2) .tag,.step:nth-child(4) .tag{background:#fff;color:var(--ink)}
.mobile-cta{display:none}
blockquote{font-size:1rem;margin-bottom:14px}
#values .step::before,figure.step::before{content:none}
#values .step{min-height:150px}
.actions{display:flex;flex-wrap:wrap;gap:12px}
.btn.ghost{background:transparent;border:1px solid var(--ink)}.btn.ghost:hover{background:var(--ink);color:#fff}
.btn.ghost.light{border-color:#fff;color:#fff}.btn.ghost.light:hover{background:#fff;color:var(--ink)}
.statement{background:linear-gradient(rgba(237,237,236,.94),rgba(237,237,236,.94)),url(https://images.unsplash.com/photo-1429497419816-9ca5cfb4571a?auto=format&fit=crop&w=1600&q=80) center/cover}
.shape{position:absolute;background:rgba(0,0,0,.05);transform:skewX(-35deg);pointer-events:none}
.sh1{left:-60px;top:80px;width:280px;height:120px}.sh2{right:-40px;bottom:60px;width:340px;height:140px;background:rgba(198,232,107,.1)}.sh3{right:-80px;top:40px;width:320px;height:130px}
.band,.dark{clip-path:polygon(0 4vw,100% 0,100% calc(100% - 4vw),0 100%);margin:-2vw 0;position:relative;z-index:2}
.band{background:var(--forest);color:#fff;padding:calc(110px + 4vw) 0;overflow:hidden}
.dark{padding:calc(110px + 4vw) 0}
.band-bg{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;filter:grayscale(1);opacity:.14}
.band .container{position:relative}
.band-head{text-align:center;margin-bottom:56px}.band-head p{color:#a9b5ae;margin-top:10px}
.band-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:16px}
.stat{background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.1);padding:32px 26px;clip-path:polygon(0 0,calc(100% - 28px) 0,100% 28px,100% 100%,0 100%);transition:background .3s,transform .3s}
.stat:hover{background:rgba(198,232,107,.1);transform:translateY(-4px)}
.si{width:34px;height:34px;color:var(--lime);margin-bottom:22px}
.stat b{display:block;font-size:clamp(2.8rem,5vw,4.2rem);font-weight:800;letter-spacing:-.04em;line-height:1;color:var(--lime)}
.stat strong{display:block;margin-top:14px;font-size:1rem;color:#fff}
.stat span{font-size:.84rem;color:#a9b5ae}
.meter{height:4px;background:rgba(255,255,255,.12);margin-top:22px;overflow:hidden}
.meter i{display:block;height:100%;width:0;background:var(--lime);transition:width 1.4s cubic-bezier(.2,.7,.2,1)}
.meter.lt{background:#ddd;margin-top:14px}.meter.lt i{background:var(--forest)}
.filters{display:flex;justify-content:center;gap:8px;margin-bottom:36px;flex-wrap:wrap}
.filters button{border:1px solid var(--ink);background:transparent;padding:9px 20px;font-weight:600;font-size:.86rem;cursor:pointer;border-radius:8px;transition:background .2s}
.filters button.active,.filters button:hover{background:var(--lime);border-color:var(--lime)}
.pf-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:16px}
.pf{background:#fff;overflow:hidden;display:flex;flex-direction:column}
.pf[hidden]{display:none}
.pf img{width:100%;aspect-ratio:4/3;object-fit:cover;clip-path:polygon(0 0,100% 0,100% 88%,0 100%);transition:transform .6s}
.pf:hover img{transform:scale(1.05)}
.pf-body{padding:4px 22px 24px}.pf-body h3{font-size:1.15rem;margin-top:8px}.pf-body p,.pf-body small{font-size:.84rem;color:var(--muted)}
.dots{position:fixed;right:18px;top:50%;transform:translateY(-50%);z-index:70;display:grid;gap:12px}
.dots a{width:10px;height:10px;border-radius:50%;background:#9aa;opacity:.5;border:2px solid #fff;box-shadow:0 0 0 1px rgba(0,0,0,.2);transition:all .25s}
.dots a.on{background:var(--lime-d);opacity:1;transform:scale(1.5)}
.js .rv{opacity:0;transform:translateY(28px);transition:opacity .8s ease,transform .8s ease}.js .rv.in{opacity:1;transform:none}
@media (prefers-reduced-motion:reduce){.js .rv{transition:none}.pf img,.stat{transition:none}}
@media (prefers-reduced-motion:no-preference){.hero-copy>*{animation:up .7s both}.hero-copy>*:nth-child(2){animation-delay:.1s}.hero-copy>*:nth-child(3){animation-delay:.2s}.hero-copy>*:nth-child(4){animation-delay:.3s}.hero-copy>*:nth-child(5){animation-delay:.4s}.hero-img img{animation:wipe 1s .1s both}.float{animation:up .7s .7s both}.f-log{animation-delay:.9s}}
@keyframes up{from{opacity:0;transform:translateY(16px)}}
@keyframes wipe{from{clip-path:polygon(100% 0,100% 0,100% 100%,100% 100%)}}

/* ---- extra visuals ---- */
.focus-wrap{position:relative;overflow:hidden}
.focus-wrap>img{width:100%;aspect-ratio:16/8;object-fit:cover;clip-path:polygon(0 0,100% 0,100% 92%,0 100%)}
.focus-wrap::after{content:"";position:absolute;inset:0;background:linear-gradient(90deg,rgba(15,32,25,.55),transparent 55%);pointer-events:none}
.pin{position:absolute;z-index:3;width:44px;height:44px;border-radius:50%;border:0;background:var(--lime);color:var(--ink);font-weight:800;cursor:pointer;transform:translate(-50%,-50%);animation:pulse 2s infinite}
.pin.on{background:#fff;animation:none;box-shadow:0 0 0 6px rgba(198,232,107,.55)}
.focus-card{position:absolute;z-index:3;left:24px;bottom:34px;max-width:330px;background:var(--forest);color:#fff;padding:22px 24px;clip-path:polygon(0 0,100% 0,100% 100%,16px 100%,0 calc(100% - 16px))}
.focus-card small{color:var(--lime);font-weight:700;font-size:.74rem;letter-spacing:.06em;text-transform:uppercase}
.focus-card h3{font-size:1.25rem;margin:6px 0}.focus-card p{font-size:.86rem;color:#c3cec7}
@keyframes pulse{0%{box-shadow:0 0 0 0 rgba(198,232,107,.7)}100%{box-shadow:0 0 0 18px rgba(198,232,107,0)}}
.parallax{position:relative;padding:150px 0;color:#fff;background:linear-gradient(rgba(15,32,25,.74),rgba(15,32,25,.74)),url(https://images.unsplash.com/photo-1504307651254-35680f356dfd?auto=format&fit=crop&w=1800&q=85) center/cover fixed;clip-path:polygon(0 0,100% 4vw,100% 100%,0 100%);margin-top:-4vw}
.parallax h2{max-width:16ch;font-size:clamp(2.4rem,6vw,4.8rem)}
.parallax-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:24px;margin-top:56px;border-top:1px solid rgba(255,255,255,.2);padding-top:28px}
.parallax-stats b{display:block;font-size:clamp(2.2rem,4.5vw,3.6rem);color:var(--lime);font-weight:800;letter-spacing:-.04em;line-height:1}
.parallax-stats span{font-size:.88rem;color:#d3dcd6}
.mosaic{display:grid;grid-template-columns:repeat(4,1fr);grid-auto-rows:230px;gap:12px}
.mosaic figure{position:relative;overflow:hidden;background:#222}
.mosaic img{width:100%;height:100%;object-fit:cover;transition:transform .7s}
.mosaic figure:hover img{transform:scale(1.07)}
.mosaic figcaption{position:absolute;inset:auto 0 0 0;padding:44px 18px 16px;color:#fff;font-weight:700;font-size:.9rem;background:linear-gradient(transparent,rgba(0,0,0,.72))}
.mosaic figcaption small{display:block;font-weight:500;color:var(--lime);font-size:.74rem}
.m1{grid-column:span 2;grid-row:span 2}.m4,.m5,.m6{grid-column:span 2}
.dark{background-image:linear-gradient(rgba(198,232,107,.05) 1px,transparent 1px),linear-gradient(90deg,rgba(198,232,107,.05) 1px,transparent 1px);background-size:48px 48px}
@media (prefers-reduced-motion:reduce){.pin{animation:none}.mosaic img{transition:none}}

/* ---- graphics ---- */
.art{position:absolute;inset:0;width:100%;height:100%;color:var(--lime)}
.mosaic figure{background:linear-gradient(160deg,var(--forest-2),var(--forest))}
.mosaic img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
.mosaic figcaption{z-index:2}
.focus-wrap{aspect-ratio:16/8;background:linear-gradient(160deg,var(--forest-2),var(--forest));clip-path:polygon(0 0,100% 0,100% 92%,0 100%)}
.focus-wrap>img{position:absolute;inset:0;height:100%;aspect-ratio:auto;clip-path:none}
.focus-wrap>svg.art{opacity:.18;mix-blend-mode:screen;pointer-events:none}
.pf img,.strip img,.card-a img{background:var(--forest-2) linear-gradient(rgba(198,232,107,.12) 1px,transparent 1px) 0 0/28px 28px,linear-gradient(90deg,rgba(198,232,107,.12) 1px,transparent 1px) 0 0/28px 28px}
img.broken{font-size:0;color:transparent;opacity:0}
.parallax{background-color:var(--forest)}
.sky{position:absolute;left:0;right:0;bottom:0;width:100%;height:90px;color:rgba(198,232,107,.14);pointer-events:none}
.vi{width:46px;height:46px;background:var(--forest);color:var(--lime);display:grid;place-items:center;margin-bottom:16px;clip-path:polygon(0 0,100% 0,100% 100%,0 100%,0 30%,30% 0)}
.vi svg{width:22px;height:22px}

/* collaborator recognition */
.collaborators-section{position:relative;isolation:isolate;overflow:hidden;padding:clamp(58px,7vw,104px) 0;background:linear-gradient(135deg,#fff 0%,#f7f9f5 58%,#eef3e9 100%);border-top:1px solid #e9ebe7;border-bottom:1px solid #e9ebe7}
.collaborators-section:before,.collaborators-section:after{content:"";position:absolute;z-index:-1;border:1px solid rgba(15,32,25,.07);border-radius:50%;pointer-events:none}
.collaborators-section:before{width:420px;height:420px;left:-230px;top:-220px;box-shadow:0 0 0 34px rgba(15,32,25,.018),0 0 0 72px rgba(15,32,25,.014)}
.collaborators-section:after{width:520px;height:520px;right:-300px;bottom:-360px;box-shadow:0 0 0 42px rgba(15,32,25,.018),0 0 0 86px rgba(15,32,25,.014)}
.collaborators-inner{text-align:center;position:relative}
.collaborators-kicker{display:inline-flex;align-items:center;gap:9px;color:var(--muted);font-size:.72rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase;margin-bottom:13px}
.collaborators-kicker:before,.collaborators-kicker:after{content:"";width:22px;height:1px;background:var(--lime-d)}
.collaborators-title{font-size:clamp(1.7rem,4vw,2.65rem);max-width:760px;margin:0 auto}
.collaborators-subtitle{color:var(--muted);font-size:clamp(.86rem,1.5vw,.98rem);line-height:1.75;margin:13px auto 34px;max-width:54ch}
.collab-network{position:relative;max-width:860px;margin:0 auto;padding:12px 12px 0}
.collab-network-lines{position:absolute;inset:0 5% 28px;width:90%;height:170px;z-index:0;pointer-events:none;opacity:.72}
.collaborator-logos{position:relative;z-index:1;display:grid;grid-template-columns:repeat(5,minmax(0,1fr));align-items:start;justify-items:center;gap:clamp(12px,3vw,34px)}
.collaborator-entry{min-width:0;width:100%;display:flex;flex-direction:column;align-items:center;gap:9px}
.collaborator-logo{position:relative;width:clamp(64px,7vw,88px);height:clamp(64px,7vw,88px);border-radius:50%;display:grid;place-items:center;overflow:hidden;background:linear-gradient(145deg,#fff,#edf1eb);border:1px solid #dfe6dd;color:var(--forest);font-size:1.25rem;font-weight:800;letter-spacing:-.04em;box-shadow:0 8px 24px rgba(15,32,25,.075);transition:transform .25s,border-color .25s,box-shadow .25s;cursor:pointer}
.collaborator-logo:before{content:"";position:absolute;inset:5px;border:1px dashed rgba(15,32,25,.16);border-radius:50%;pointer-events:none}
.collaborator-logo:after{content:"";position:absolute;width:9px;height:9px;right:7px;bottom:8px;border-radius:50%;background:var(--lime-d);border:2px solid #fff}
.collaborator-logo:hover,.collaborator-logo:focus-visible{transform:translateY(-5px) scale(1.035);border-color:var(--lime-d);box-shadow:0 14px 30px rgba(15,32,25,.13)}
.collaborator-logo img{width:100%;height:100%;object-fit:contain;padding:13px}
.collaborator-mark{position:absolute;inset:0;display:grid;place-items:center}
.collaborator-mark svg{position:absolute;width:34px;height:34px;opacity:.13;stroke:currentColor;fill:none;stroke-width:1.5}
.collaborator-mark b{position:relative;z-index:1}
.collaborator-name{max-width:130px;color:#39443d;font-size:.72rem;font-weight:700;line-height:1.35;text-align:center;overflow-wrap:anywhere}
.collaborator-entry:nth-child(2) .collaborator-logo{background:linear-gradient(145deg,#fff,#e9eff0)}
.collaborator-entry:nth-child(3) .collaborator-logo{background:linear-gradient(145deg,#fff,#f2eee7)}
.collaborator-entry:nth-child(4) .collaborator-logo{background:linear-gradient(145deg,#fff,#edf1e9)}
.collaborator-entry.more-entry{gap:8px}
.collaborator-more{background:var(--forest);color:var(--lime);border-color:var(--forest);font-size:1rem}
.collaborator-more:before{border-color:rgba(255,255,255,.25)}
.collaborator-more:after{display:none}
.collaborator-caption{display:block;color:var(--muted);font-size:.7rem;font-weight:700;text-align:center}
.collab-footnote{display:flex;justify-content:center;align-items:center;gap:8px;margin:28px auto 0;color:#68736c;font-size:.75rem}
.collab-footnote svg{width:15px;height:15px;color:#7b9b43;flex:none}
.collab-expanded{width:min(900px,100%);margin:34px auto 0;padding:clamp(18px,3vw,28px);border:1px solid #e1e8df;border-radius:20px;background:rgba(255,255,255,.9);box-shadow:0 18px 48px rgba(15,32,25,.08);text-align:left;animation:collabExpandIn .28s ease both}
.collab-expanded[hidden]{display:none}
@keyframes collabExpandIn{from{opacity:0;transform:translateY(-9px)}to{opacity:1;transform:translateY(0)}}
.collab-dialog-head{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;margin-bottom:20px}
.collab-dialog-head h3{font-size:1.35rem}
.collab-dialog-head p{font-size:.82rem;color:var(--muted);margin-top:5px}
.collab-dialog-close{width:38px;height:38px;border:1px solid #e4e8e3;border-radius:50%;background:#f7f8f6;font-size:1.2rem;cursor:pointer;flex:none}
.collab-dialog-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.collab-dialog-item{display:flex;align-items:center;gap:12px;min-width:0;padding:12px;border:1px solid #e8ece6;border-radius:12px;background:#fbfcfa}
.collab-dialog-mark{width:42px;height:42px;display:grid;place-items:center;flex:none;border-radius:50%;background:var(--forest);color:var(--lime);font-weight:800}
.collab-dialog-item strong{display:block;font-size:.82rem;line-height:1.35}
.collab-dialog-item small{display:block;color:var(--muted);font-size:.7rem;margin-top:3px}
@media(max-width:700px){
 .collaborators-section{padding:54px 0}
 .collaborators-subtitle{margin-bottom:25px}
 .collab-network{padding:8px 0 0}
 .collab-network-lines{display:none}
 .collaborator-logos{grid-template-columns:repeat(3,minmax(0,1fr));row-gap:22px;column-gap:10px}
 .collaborator-logo{width:68px;height:68px}
 .collaborator-name{font-size:.68rem;max-width:112px}
 .collab-footnote{max-width:34ch;line-height:1.5}
}
@media(max-width:420px){.collab-dialog-grid{grid-template-columns:1fr}}
@media(max-width:380px){
 .collaborator-logos{grid-template-columns:repeat(2,minmax(0,1fr))}
 .collaborator-logo{width:64px;height:64px}
 .collab-expanded{margin-top:26px}.collab-dialog-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(prefers-reduced-motion:reduce){.collaborator-logo{transition:none}.collaborator-logo:hover{transform:none}}
@media(max-width:900px){
.focus-wrap{aspect-ratio:auto;min-height:420px;display:flex;flex-direction:column;justify-content:flex-end}.focus-card{margin:16px}
.parallax{background-attachment:scroll;padding:100px 0}.parallax-stats{grid-template-columns:1fr}
.mosaic{grid-template-columns:1fr 1fr;grid-auto-rows:170px}.m1{grid-column:span 2}.m4,.m5,.m6{grid-column:span 1}
.focus-wrap>img{aspect-ratio:4/3}.focus-card{position:relative;left:0;bottom:0;max-width:none;margin-top:-30px}.pin{width:36px;height:36px}
.nav-links{display:none;position:absolute;top:72px;left:0;right:0;background:#fff;flex-direction:column;padding:20px 4%;gap:16px;border-bottom:1px solid #eee}
.nav-links.active{display:flex}
.menu-toggle{display:block}
.nav-cta .pill{display:none}
.hero-grid,.dark-grid,.cards,.card-a{grid-template-columns:1fr}
.hero-grid{display:block;min-height:0}
.hero-copy{width:100%;padding:40px 0 32px}
.hero-img{position:relative;width:100%;height:340px}
.hero-img img{clip-path:polygon(0 8%,100% 0,100% 100%,0 100%)}
.hero-img::before,.f-log{display:none}
.f-req{left:4%;right:4%;bottom:16px;width:auto}
.trust .note{margin-left:0}
.card-a img{height:200px;clip-path:polygon(0 18%,100% 0,100% 100%,0 100%)}
.stats,.steps{grid-template-columns:1fr 1fr}
.foot{grid-template-columns:1fr 1fr}
.statement-in{padding-left:0}
.sec{padding:64px 0}
.strip,.pf-grid{grid-template-columns:1fr}
.band-grid{grid-template-columns:1fr 1fr}
.dots{display:none}
.mobile-cta{display:block;position:fixed;left:12px;right:12px;bottom:12px;z-index:60;background:var(--lime);text-align:center;font-weight:700;padding:14px;border-radius:10px;box-shadow:0 6px 20px rgba(0,0,0,.2)}
body{padding-bottom:78px}
}

/* ARCHION 4D progress showcase */
#archion-3d-progress{background:#f3efe8;padding:88px 0}
#archion-3d-progress .a3d-head{display:flex;justify-content:space-between;align-items:end;gap:28px;margin-bottom:30px}
#archion-3d-progress .a3d-head .lead{margin-top:14px}
#archion-3d-progress .a3d-shell{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(260px,.75fr);background:#2b2724;border:1px solid #4a3f36;border-radius:18px;overflow:hidden;box-shadow:0 24px 70px rgba(43,33,24,.16)}
#archion-3d-progress .a3d-stage{position:relative;min-height:480px;background:radial-gradient(ellipse at 50% 42%,#4a4038 0%,#2f2a26 48%,#211d1a 100%);overflow:hidden}
#archion-3d-progress #archionBuilding3D{position:absolute;inset:0;width:100%;height:100%;display:block;touch-action:pan-y;cursor:grab}
#archion-3d-progress #archionBuilding3D:active{cursor:grabbing}
#archion-3d-progress .a3d-hint{position:absolute;left:22px;top:20px;color:#efe6d8;font-size:.72rem;letter-spacing:.12em;text-transform:uppercase;pointer-events:none}
#archion-3d-progress .a3d-live{position:absolute;right:20px;top:18px;padding:7px 11px;border:1px solid rgba(201,160,106,.4);border-radius:99px;color:#e6c697;background:rgba(30,24,20,.5);font-size:.72rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
#archion-3d-progress .a3d-panel{padding:34px 30px;color:#f8f3ea;display:flex;flex-direction:column;justify-content:center}
#archion-3d-progress .a3d-eyebrow{color:#c9a06a;font-size:.72rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
#archion-3d-progress .a3d-panel h3{font-size:1.7rem;margin:12px 0 8px}
#archion-3d-progress .a3d-panel p{color:#cfc3b2;font-size:.86rem;line-height:1.7}
#archion-3d-progress .a3d-percent{font-size:clamp(3.2rem,6vw,4.8rem);font-weight:800;letter-spacing:-.07em;line-height:1;color:#c9a06a;margin:25px 0 8px;font-variant-numeric:tabular-nums}
#archion-3d-progress .a3d-progress-track{height:6px;border-radius:99px;background:#4a3f36;overflow:hidden;margin:10px 0 24px}
#archion-3d-progress .a3d-progress-track span{display:block;width:78%;height:100%;background:#c9a06a;border-radius:inherit;transition:width .35s ease}
#archion-3d-progress .a3d-stage-label{display:flex;justify-content:space-between;color:#b9ab98;font-size:.72rem;margin-bottom:10px}
#archion-3d-progress .a3d-controls{display:grid;grid-template-columns:repeat(5,1fr);gap:7px}
#archion-3d-progress .a3d-controls button{border:1px solid #6b5a49;background:#3a322c;color:#f3ece2;border-radius:8px;padding:10px 3px;font-size:.74rem;font-weight:800;cursor:pointer;transition:background .2s,border-color .2s,color .2s}
#archion-3d-progress .a3d-controls button:hover,#archion-3d-progress .a3d-controls button.active{background:#c9a06a;border-color:#c9a06a;color:#2b2118}
#archion-3d-progress .a4d-timeline{margin-top:22px;padding-top:18px;border-top:1px solid #4a3f36}
#archion-3d-progress .a4d-timehead{display:flex;align-items:center;justify-content:space-between;gap:12px;color:#efe6d8;font-size:.75rem;font-weight:700;margin-bottom:10px}
#archion-3d-progress .a4d-timehead output{color:#c9a06a;font-variant-numeric:tabular-nums}
#archion-3d-progress .a4d-range{width:100%;accent-color:#c9a06a;cursor:pointer}
#archion-3d-progress .a4d-timepoints{display:flex;justify-content:space-between;color:#b9ab98;font-size:.64rem;margin-top:4px}
#archion-3d-progress .a4d-actions{display:flex;align-items:center;gap:8px;margin-top:14px;flex-wrap:wrap}
#archion-3d-progress .a4d-actions button,#archion-3d-progress .a4d-actions select{border:1px solid #6b5a49;background:#3a322c;color:#f3ece2;border-radius:8px;padding:9px 12px;font-size:.74rem;font-weight:800;cursor:pointer}
#archion-3d-progress .a4d-actions button.primary{background:#c9a06a;color:#2b2118;border-color:#c9a06a}
#archion-3d-progress .a4d-clock{color:#b9ab98;font-size:.68rem;margin-left:auto}
#archion-3d-progress .a3d-note{margin-top:20px!important;padding-top:16px;border-top:1px solid #4a3f36;font-size:.72rem!important;color:#b9ab98!important}
#archion-3d-progress .a3d-fallback{position:absolute;inset:0;display:none;align-items:center;justify-content:center;padding:30px;color:#f3ece2;text-align:center}
@media(max-width:900px){#archion-3d-progress{padding:64px 0}#archion-3d-progress .a3d-head{display:block}#archion-3d-progress .a3d-shell{grid-template-columns:1fr}#archion-3d-progress .a3d-stage{min-height:390px}#archion-3d-progress .a3d-panel{padding:26px 22px}}
@media(prefers-reduced-motion:reduce){#archion-3d-progress .a3d-progress-track span,#archion-3d-progress .a3d-controls button{transition:none}}
</style>
</head>
<body>
<svg width="0" height="0" style="position:absolute" aria-hidden="true"><defs><symbol id="s-tower" viewBox="0 0 400 300" preserveAspectRatio="xMidYMax slice"><circle cx="320" cy="70" r="34" fill="currentColor" opacity=".22"/><rect x="30" y="110" width="90" height="190" fill="#1f4036"/><rect x="135" y="40" width="120" height="260" fill="#2a5446"/><rect x="270" y="130" width="100" height="170" fill="#1f4036"/><path stroke="currentColor" stroke-opacity=".55" stroke-width="4" stroke-dasharray="6 8" d="M40 125h70M40 139h70M40 153h70M40 167h70M40 181h70M40 195h70M40 209h70M40 223h70M40 237h70M40 251h70M40 265h70M40 279h70"/><path stroke="currentColor" stroke-opacity=".55" stroke-width="4" stroke-dasharray="6 8" d="M147 56h96M147 70h96M147 84h96M147 98h96M147 112h96M147 126h96M147 140h96M147 154h96M147 168h96M147 182h96M147 196h96M147 210h96M147 224h96M147 238h96M147 252h96M147 266h96M147 280h96"/><path stroke="currentColor" stroke-opacity=".55" stroke-width="4" stroke-dasharray="6 8" d="M280 145h80M280 159h80M280 173h80M280 187h80M280 201h80M280 215h80M280 229h80M280 243h80M280 257h80M280 271h80"/><path d="M0 290h400v10H0z" fill="currentColor" opacity=".5"/></symbol><symbol id="s-crane" viewBox="0 0 400 300" preserveAspectRatio="xMidYMax slice"><circle cx="320" cy="70" r="34" fill="currentColor" opacity=".22"/><rect x="40" y="200" width="110" height="100" fill="#1f4036"/><rect x="250" y="170" width="120" height="130" fill="#1f4036"/><path stroke="currentColor" stroke-opacity=".55" stroke-width="4" stroke-dasharray="6 8" d="M50 212h90M50 226h90M50 240h90M50 254h90M50 268h90M50 282h90"/><path stroke="currentColor" stroke-opacity=".55" stroke-width="4" stroke-dasharray="6 8" d="M260 182h100M260 196h100M260 210h100M260 224h100M260 238h100M260 252h100M260 266h100M260 280h100"/><path d="M190 300L198 286L182 272L198 258L182 244L198 230L182 216L198 202L182 188L198 174L182 160L198 146L182 132L198 118L182 104L198 90L182 76L198 62L182 48" fill="none" stroke="currentColor" stroke-width="3"/><path d="M182 300V40M198 300V40" stroke="currentColor" stroke-width="4"/><path d="M40 40H360M40 40l150-30 150 30" stroke="currentColor" stroke-width="4" fill="none"/><rect x="300" y="40" width="40" height="22" fill="currentColor"/><path d="M110 40v90" stroke="currentColor" stroke-width="2"/><rect x="100" y="130" width="20" height="14" fill="currentColor"/><path d="M0 290h400v10H0z" fill="currentColor" opacity=".5"/></symbol><symbol id="s-bridge" viewBox="0 0 400 300" preserveAspectRatio="xMidYMax slice"><circle cx="320" cy="70" r="34" fill="currentColor" opacity=".22"/><path d="M0 200h400" stroke="currentColor" stroke-width="8"/><rect x="74" y="60" width="12" height="150" fill="currentColor"/><rect x="314" y="60" width="12" height="150" fill="currentColor"/><path d="M80 70L110 200M320 70L110 200M80 70L134 200M320 70L134 200M80 70L158 200M320 70L158 200M80 70L182 200M320 70L182 200M80 70L206 200M320 70L206 200M80 70L230 200M320 70L230 200M80 70L254 200M320 70L254 200M80 70L278 200M320 70L278 200" stroke="currentColor" stroke-width="1.5" opacity=".6" fill="none"/><path d="M0 250q25-10 50 0t50 0 50 0 50 0 50 0 50 0 50 0 50 0v50H0z" fill="#1f4036"/></symbol><symbol id="s-houses" viewBox="0 0 400 300" preserveAspectRatio="xMidYMax slice"><circle cx="320" cy="70" r="34" fill="currentColor" opacity=".22"/><rect x="30" y="190" width="70" height="100" fill="#1f4036"/><path d="M22 192L65 140L108 192z" fill="#2a5446"/><rect x="56" y="240" width="18" height="50" fill="currentColor" opacity=".7"/><rect x="42" y="206" width="14" height="14" fill="currentColor" opacity=".6"/><rect x="74" y="206" width="14" height="14" fill="currentColor" opacity=".6"/><rect x="150" y="190" width="70" height="100" fill="#1f4036"/><path d="M142 192L185 140L228 192z" fill="#2a5446"/><rect x="176" y="240" width="18" height="50" fill="currentColor" opacity=".7"/><rect x="162" y="206" width="14" height="14" fill="currentColor" opacity=".6"/><rect x="194" y="206" width="14" height="14" fill="currentColor" opacity=".6"/><rect x="270" y="190" width="70" height="100" fill="#1f4036"/><path d="M262 192L305 140L348 192z" fill="#2a5446"/><rect x="296" y="240" width="18" height="50" fill="currentColor" opacity=".7"/><rect x="282" y="206" width="14" height="14" fill="currentColor" opacity=".6"/><rect x="314" y="206" width="14" height="14" fill="currentColor" opacity=".6"/><path d="M0 290h400v10H0z" fill="currentColor" opacity=".5"/></symbol><symbol id="s-warehouse" viewBox="0 0 400 300" preserveAspectRatio="xMidYMax slice"><circle cx="320" cy="70" r="34" fill="currentColor" opacity=".22"/><rect x="60" y="150" width="280" height="140" fill="#1f4036"/><path d="M60 150l70 -40v40z" fill="#2a5446"/><path d="M130 150l70 -40v40z" fill="#2a5446"/><path d="M200 150l70 -40v40z" fill="#2a5446"/><path d="M270 150l70 -40v40z" fill="#2a5446"/><rect x="90" y="200" width="60" height="90" fill="currentColor" opacity=".6"/><rect x="170" y="200" width="60" height="90" fill="currentColor" opacity=".6"/><rect x="250" y="200" width="60" height="90" fill="currentColor" opacity=".6"/><path d="M0 290h400v10H0z" fill="currentColor" opacity=".5"/></symbol><symbol id="s-steel" viewBox="0 0 400 300" preserveAspectRatio="xMidYMax slice"><circle cx="320" cy="70" r="34" fill="currentColor" opacity=".22"/><g stroke="currentColor" stroke-width="5" fill="none"><path d="M60 300V60"/><path d="M160 300V60"/><path d="M260 300V60"/><path d="M360 300V60"/><path d="M40 60H380"/><path d="M40 140H380"/><path d="M40 220H380"/><path d="M60 60l100 80" stroke-width="2.5" opacity=".6"/><path d="M60 140l100 80" stroke-width="2.5" opacity=".6"/><path d="M160 60l100 80" stroke-width="2.5" opacity=".6"/><path d="M160 140l100 80" stroke-width="2.5" opacity=".6"/><path d="M260 60l100 80" stroke-width="2.5" opacity=".6"/><path d="M260 140l100 80" stroke-width="2.5" opacity=".6"/></g><path d="M0 290h400v10H0z" fill="currentColor" opacity=".5"/></symbol><symbol id="s-plan" viewBox="0 0 400 300" preserveAspectRatio="xMidYMax slice"><g fill="none" stroke="currentColor" stroke-width="3" opacity=".8"><rect x="70" y="50" width="260" height="190"/><path d="M70 150h120M190 50v190M190 160h140M250 160v80"/><path d="M70 270h260M70 262v16M330 262v16M350 50v190M342 50h16M342 240h16" stroke-width="2"/></g></symbol><symbol id="s-skyline" viewBox="0 0 1200 120" preserveAspectRatio="none"><rect x="0" y="70" width="60" height="50" fill="currentColor"/><rect x="70" y="40" width="40" height="80" fill="currentColor"/><rect x="120" y="60" width="70" height="60" fill="currentColor"/><rect x="200" y="20" width="50" height="100" fill="currentColor"/><rect x="260" y="50" width="80" height="70" fill="currentColor"/><rect x="350" y="30" width="40" height="90" fill="currentColor"/><rect x="400" y="65" width="70" height="55" fill="currentColor"/><rect x="480" y="10" width="50" height="110" fill="currentColor"/><rect x="540" y="55" width="90" height="65" fill="currentColor"/><rect x="640" y="35" width="40" height="85" fill="currentColor"/><rect x="690" y="70" width="70" height="50" fill="currentColor"/><rect x="770" y="15" width="50" height="105" fill="currentColor"/><rect x="830" y="50" width="80" height="70" fill="currentColor"/><rect x="920" y="25" width="40" height="95" fill="currentColor"/><rect x="970" y="60" width="70" height="60" fill="currentColor"/><rect x="1050" y="40" width="50" height="80" fill="currentColor"/><rect x="1110" y="65" width="90" height="55" fill="currentColor"/></symbol></defs></svg>

<header>
    <div class="container wide navbar">
        <a href="index.php" class="logo"><b>A</b>ARCHION</a>
        <nav class="nav-links" id="navLinks">
            <a href="#home">Home</a>
            <a href="#projects">Modules</a>
            <a href="#about">About</a>
            <a href="#workspace">Roles</a>
            <a href="#workflow">How it works</a>
            <a href="#values">Values</a>
        </nav>
        <div class="nav-cta">
            <a href="login.php" class="pill"><i>↗</i>Log in to your workspace</a>
            <button class="menu-toggle" id="menuToggle" aria-label="Toggle menu">☰</button>
        </div>
    </div>
</header>

<main>
<section class="hero" id="home">
    <div class="hero-main">
        <div class="container wide hero-grid">
            <div class="hero-copy">
                <h1>Every site, crew and request in one record.</h1>
                <p class="lead">ARCHION is a construction work information management system built around three defined roles—Administrators, Project Managers, and Site Engineers. Track projects, route material requests, expenses, and progress reports for review, and keep a full audit trail of every decision.</p>
                <div class="actions">
                    <a class="btn" href="login.php">Log in to your workspace <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    <a class="btn ghost" href="request_account.php">Request an account</a>
                </div>
            </div>
        </div>
        <div class="hero-img">
            <img src="https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=1600&q=80" alt="Glass and concrete towers seen from below">
            <div class="float f-log">
                <i><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg></i>
                <div><strong>Progress report approved</strong><small>Commercial Tower Wing A &middot; 78% complete</small></div>
            </div>
            <div class="float f-req">
                <div class="row"><small>Material request</small><span class="tag t-pend">Pending review</span></div>
                <strong>Rebar 16mm &times; 200 pcs</strong>
                <small>Logistics Hub Alpha &middot; awaiting project manager review</small>
            </div>
        </div>
    </div>
    <div class="trust">
        <div class="container wide">
            <small>Everything in one workspace</small>
            <a href="#projects"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 21h18M5 21V7l7-4 7 4v14"/></svg>Projects</a>
            <a href="#projects"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="9" cy="8" r="3.2"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6"/></svg>Workforce</a>
            <a href="#projects"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M21 8 12 3 3 8v8l9 5 9-5V8zM3 8l9 5 9-5"/></svg>Materials</a>
            <a href="#projects"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/></svg>Equipment</a>
            <a href="#workflow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 6v12"/></svg>Expenses</a>
            <span class="note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6l8-3z"/><path d="M9 12l2 2 4-4"/></svg>3 database roles &middot; full audit trail</span>
        </div>
    </div>
</section>

<section class="sec" id="projects" style="background:var(--grey)"><i class="shape sh3"></i>
    <div class="container">
        <div class="sec-head">
            <h2>What you manage in ARCHION</h2>
            <p class="lead">Every module reads from the same database, so a material transaction, expense approval, or progress report updates the project record immediately.</p>
        </div>
        <div class="cards">
            <article class="card card-a">
                <div class="txt">
                    <div>
                        <h3>Projects, tracked to the last task</h3>
                        <div class="rule"></div>
                        <strong>12 active projects</strong>
                        <p>Live status, budgets, work schedules, and progress reports for every site.</p>
                    </div>
                    <a class="btn" href="login.php" style="align-self:flex-start">Open projects</a>
                </div>
                <img src="https://images.unsplash.com/photo-1429497419816-9ca5cfb4571a?auto=format&fit=crop&w=800&q=80" alt="Steel structure on site" loading="lazy">
            </article>
            <article class="card card-b">
                <img class="card-visual" src="https://images.unsplash.com/photo-1504307651254-35680f356dfd?auto=format&fit=crop&w=900&q=85" alt="Construction crew working on site" loading="lazy">
                <h3>Workforce and assignments</h3>
                <div><strong>148 workers on site</strong><p>Assign trade workers to projects, track daily rates, and manage schedules.</p></div>
            </article>
            <article class="card card-c">
                <img class="card-visual" src="https://images.unsplash.com/photo-1581094288338-2314dddb7ece?auto=format&fit=crop&w=900&q=85" alt="Construction machinery and equipment" loading="lazy">
                <h3>Materials and equipment</h3>
                <div><strong>Reorder-level alerts</strong><p>Track stock transactions, equipment availability, and maintenance schedules.</p></div>
            </article>
        </div>
    </div>
</section>

<section class="sec" id="site">
    <div class="container">
        <div class="sec-head"><h2>One site, every moving part</h2><p class="lead">Tap a marker to see which module records it.</p></div>
        <div class="focus-wrap">
            <svg class="art" aria-hidden="true"><use href="#s-crane"/></svg><img src="https://images.unsplash.com/photo-1504307651254-35680f356dfd?auto=format&fit=crop&w=1400&q=85" alt="Tower cranes over a building site" onerror="this.remove()">
            <button class="pin on" style="left:62%;top:24%" data-t="Equipment" data-h="Cranes and heavy machinery" data-p="Track condition status, project deployment, and scheduled maintenance costs.">1</button>
            <button class="pin" style="left:34%;top:68%" data-t="Workforce" data-h="Workers and project assignments" data-p="Assign workers by trade and role to active projects and manage work schedules.">2</button>
            <button class="pin" style="left:80%;top:72%" data-t="Materials" data-h="Stock and material requests" data-p="Site engineers request materials; project managers approve and log in/out transactions.">3</button>
            <button class="pin" style="left:48%;top:42%" data-t="Progress reports" data-h="Accomplishments and issues logged" data-p="Site engineers record work accomplished, percentage complete, and site issues for manager review.">4</button>
            <div class="focus-card" aria-live="polite"><small id="fcT">Equipment</small><h3 id="fcH">Cranes and heavy machinery</h3><p id="fcP">Track condition status, project deployment, and scheduled maintenance costs.</p></div>
        </div>
    </div>
</section>

<section id="archion-3d-progress" aria-labelledby="archion-3d-title">
    <div class="container">
        <div class="a3d-head">
            <div><span class="a3d-eyebrow" style="color:#8a6a3f">Construction, visualized</span><h2 id="archion-3d-title">Watch the structure take shape.</h2><p class="lead">Explore a 3D concept model through key construction milestones. Select a stage or drag the model to inspect it from every angle.</p></div>
        </div>
        <div class="a3d-shell">
            <div class="a3d-stage">
                <div class="a3d-hint">ARCHION · 4D CONSTRUCTION SIMULATION</div><div class="a3d-live">● 3D + TIME</div>
                <canvas id="archionBuilding3D" aria-label="Interactive three-dimensional model of a building under construction"></canvas>
                <div class="a3d-fallback" id="archion3DFallback">The 3D preview needs an internet connection to load its graphics engine. The project progress controls remain available.</div>
            </div>
            <aside class="a3d-panel">
                <span class="a3d-eyebrow">Project milestone</span>
                <h3 id="archion3DStageTitle">Structural frame</h3>
                <p id="archion3DStageCopy">The main timber frame is rising. CLT floor panels, glulam posts and beams and the central timber core are taking shape.</p>
                <div class="a3d-percent" id="archion3DPercent" aria-live="polite">78%</div>
                <div class="a3d-progress-track" role="progressbar" aria-label="Illustrative construction progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="78" id="archion3DProgress"><span></span></div>
                <div class="a3d-stage-label"><span>Construction stage</span><span id="archion3DStageCount">Stage 4 of 5</span></div>
                <div class="a3d-controls" role="group" aria-label="Choose a construction stage">
                    <button type="button" data-stage="12">12%</button><button type="button" data-stage="41">41%</button><button type="button" data-stage="62">62%</button><button type="button" data-stage="78" class="active" aria-pressed="true">78%</button><button type="button" data-stage="100">100%</button>
                </div>
                <div class="a4d-timeline" aria-label="Construction time simulation controls">
                    <div class="a4d-timehead"><label for="archion4DTime">PROJECT TIMELINE</label><output id="archion4DTimeLabel" for="archion4DTime">Week 18 · Structural frame</output></div>
                    <input class="a4d-range" id="archion4DTime" type="range" min="0" max="100" step="1" value="78" aria-label="Move through construction timeline">
                    <div class="a4d-timepoints"><span>Week 1</span><span>Week 12</span><span>Week 24</span><span>Week 36</span><span>Week 48</span></div>
                    <div class="a4d-actions">
                        <button type="button" class="primary" id="archion4DPlay" aria-pressed="false">▶ Play timeline</button>
                        <button type="button" id="archion4DReset">↺ Reset</button>
                        <select id="archion4DSpeed" aria-label="Playback speed"><option value="1">1× speed</option><option value="2" selected>2× speed</option><option value="4">4× speed</option></select>
                        <span class="a4d-clock" id="archion4DStatus" aria-live="polite">Paused · Week 38</span>
                    </div>
                </div>
                <p class="a3d-note">4D concept simulation: the third dimension shows the building; the timeline adds construction sequence over time. Sample schedule only — connect verified ARCHION project dates and progress records for live 4D BIM.</p>
            </aside>
        </div>
    </div>
</section>

<section class="sec" style="padding-bottom:0">
    <div class="container">
        <div class="sec-head"><h2>Verified records from the field</h2><p class="lead">Site engineers submit structured progress reports, material requests, and expenses for project manager review and approval.</p></div>
        <div class="strip">
            <figure><img src="https://images.unsplash.com/photo-1504307651254-35680f356dfd?auto=format&fit=crop&w=800&q=80" alt="Site crew at work" loading="lazy"><figcaption>Progress reports and completion logs</figcaption></figure>
            <figure><img src="https://images.unsplash.com/photo-1581094288338-2314dddb7ece?auto=format&fit=crop&w=800&q=80" alt="Heavy equipment on site" loading="lazy"><figcaption>Equipment condition and maintenance</figcaption></figure>
            <figure><img src="https://images.unsplash.com/photo-1503387762-592deb58ef4e?auto=format&fit=crop&w=800&q=80" alt="Site planning" loading="lazy"><figcaption>Work schedules and project staffing</figcaption></figure>
        </div>
    </div>
</section>

<section class="sec statement" id="about">
    <svg class="sky" aria-hidden="true"><use href="#s-skyline"/></svg>
    <div class="container statement-in">
        <h2>Scattered records slow projects down. ARCHION fixes that.</h2>
        <p class="lead">Manual record-keeping causes progress delays, material loss, and slow expense tracking. ARCHION centralizes projects, worker assignments, materials, equipment, schedules, and expenses behind role-based access.</p>
        <a class="btn" href="#workflow">See how it works <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
    </div>
</section>

<section class="band" id="numbers">
    <img class="band-bg" src="https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=1600&q=80" alt="" loading="lazy">
    <i class="shape sh1"></i><i class="shape sh2"></i>
    <div class="container">
        <div class="band-head"><h2>ARCHION by the numbers</h2><p>Live figures from the administrator dashboard.</p></div>
        <div class="band-grid">
            <div class="stat" data-w="75%"><svg class="si" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V7l7-4 7 4v14"/></svg><b data-to="12" data-dec="0" data-pre="" data-suf="">12</b><strong>Active projects</strong><span>Tracked in real time</span><div class="meter"><i></i></div></div>
            <div class="stat" data-w="90%"><svg class="si" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM3 20c0-3.3 2.7-6 6-6s6 2.7 6 6M17 5a3 3 0 0 1 0 6M19 14c1.8.8 2 3 2 5"/></svg><b data-to="148" data-dec="0" data-pre="" data-suf="">148</b><strong>Workers on site</strong><span>Assigned and accounted for</span><div class="meter"><i></i></div></div>
            <div class="stat" data-w="68.4%"><svg class="si" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19V5M4 19h16M8 15l3-4 3 2 5-7"/></svg><b data-to="68.4" data-dec="1" data-pre="" data-suf="%">68.4%</b><strong>Average progress</strong><span>Across active projects</span><div class="meter"><i></i></div></div>
            <div class="stat" data-w="88%"><svg class="si" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v9l5 3M12 21a9 9 0 1 1 0-18 9 9 0 0 1 0 18z"/></svg><b data-to="2" data-dec="0" data-pre="&lt;" data-suf="s">&lt;2s</b><strong>Dashboard load</strong><span>Built for site tablets</span><div class="meter"><i></i></div></div>
        </div>
    </div>
</section>

<?php if (!empty($collaborators)): ?>
<section class="collaborators-section" id="collaborators" aria-labelledby="collaborators-title">
    <div class="container collaborators-inner">
        <span class="collaborators-kicker">Built through collaboration</span>
        <h2 class="collaborators-title" id="collaborators-title">A network behind every project.</h2>
        <p class="collaborators-subtitle">ARCHION brings project teams and delivery partners into one coordinated workspace.</p>
        <div class="collab-network">
            <svg class="collab-network-lines" viewBox="0 0 800 170" preserveAspectRatio="none" aria-hidden="true">
                <path d="M80 78 Q400 165 720 78 M240 78 Q400 145 560 78 M400 78 L400 125" fill="none" stroke="#b9c9b4" stroke-width="1.3" stroke-dasharray="4 7"/>
                <circle cx="400" cy="125" r="4" fill="#c6e86b"/>
            </svg>
            <div class="collaborator-logos" aria-label="Featured project collaborators">
                <?php foreach (array_slice($collaborators, 0, 4) as $index => $c): ?>
                    <div class="collaborator-entry">
                        <button class="collaborator-logo" type="button"
                            data-collab-open
                            data-name="<?php echo htmlspecialchars($c['name'], ENT_QUOTES); ?>"
                            aria-label="View <?php echo htmlspecialchars($c['name']); ?>">
                            <?php if (!empty($c['logo'])): ?>
                                <img src="<?php echo htmlspecialchars($c['logo']); ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <span class="collaborator-mark" aria-hidden="true">
                                    <svg viewBox="0 0 40 40"><path d="M7 33V13l13-7 13 7v20M12 33V17h16v16M17 33V22h6v11M4 33h32"/></svg>
                                    <b><?php echo htmlspecialchars(mb_strtoupper(mb_substr($c['name'], 0, 1))); ?></b>
                                </span>
                            <?php endif; ?>
                        </button>
                        <span class="collaborator-name"><?php echo htmlspecialchars($c['name']); ?></span>
                    </div>
                <?php endforeach; ?>
                <?php if (count($collaborators) > 4): ?>
                    <div class="collaborator-entry more-entry">
                        <button class="collaborator-logo collaborator-more" type="button" id="showAllCollaborators" aria-expanded="false" aria-controls="collaboratorsExpanded" aria-label="Show all collaborators">
                            +<?php echo count($collaborators)-4; ?>
                        </button>
                        <span class="collaborator-caption">more partners</span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <p class="collab-footnote">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/><path d="m9 12 2 2 4-4"/></svg>
            A shared network for coordinated project delivery
        </p>
    </div>
    <div class="collab-expanded" id="collaboratorsExpanded" aria-labelledby="collabDialogTitle" hidden>
        <div class="collab-dialog-inner">
            <div class="collab-dialog-head">
                <div><h3 id="collabDialogTitle">Our project network</h3><p>Meet the collaborators represented in this workspace.</p></div>
                <button class="collab-dialog-close" type="button" id="closeCollaborators" aria-label="Collapse collaborators">−</button>
            </div>
            <div class="collab-dialog-grid">
                <?php foreach ($collaborators as $c): ?>
                    <div class="collab-dialog-item">
                        <span class="collab-dialog-mark"><?php echo htmlspecialchars(mb_strtoupper(mb_substr($c['name'], 0, 1))); ?></span>
                        <span><strong><?php echo htmlspecialchars($c['name']); ?></strong><small>Project collaborator</small></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="sec" id="portfolio">
    <i class="shape sh3"></i>
    <div class="container">
        <div class="sec-head"><h2>Projects managed on ARCHION</h2><p class="lead">A sample of the sites recorded in the system, from planning to completion.</p></div>
        <div class="filters" role="group" aria-label="Filter projects">
            <button class="active" data-f="all">All</button><button data-f="commercial">Commercial</button><button data-f="residential">Residential</button><button data-f="infrastructure">Infrastructure</button>
        </div>
        <div class="pf-grid">
            <article class="pf" data-cat="commercial"><img src="https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=800&q=80" alt="Commercial Tower Wing A" loading="lazy"><div class="pf-body"><span class="tag t-pend">Ongoing</span><h3>Commercial Tower Wing A</h3><p>Business district &middot; Commercial</p><div class="meter lt"><i style="width:78%"></i></div><small>78% complete</small></div></article>
            <article class="pf" data-cat="commercial"><img src="https://images.unsplash.com/photo-1581094288338-2314dddb7ece?auto=format&fit=crop&w=800&q=80" alt="Logistics Hub Alpha" loading="lazy"><div class="pf-body"><span class="tag t-pend">Ongoing</span><h3>Logistics Hub Alpha</h3><p>Industrial zone &middot; Commercial</p><div class="meter lt"><i style="width:62%"></i></div><small>62% complete</small></div></article>
            <article class="pf" data-cat="commercial"><img src="https://images.unsplash.com/photo-1504307651254-35680f356dfd?auto=format&fit=crop&w=800&q=80" alt="Warehouse Annex" loading="lazy"><div class="pf-body"><span class="tag t-pend">Ongoing</span><h3>Warehouse Annex</h3><p>Port area &middot; Commercial</p><div class="meter lt"><i style="width:41%"></i></div><small>41% complete</small></div></article>
            <article class="pf" data-cat="residential"><img src="https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?auto=format&fit=crop&w=800&q=80" alt="Riverside Townhomes" loading="lazy"><div class="pf-body"><span class="tag t-ok">Completed</span><h3>Riverside Townhomes</h3><p>Riverside district &middot; Residential</p><div class="meter lt"><i style="width:100%"></i></div><small>100% complete</small></div></article>
            <article class="pf" data-cat="infrastructure"><img src="https://images.unsplash.com/photo-1589939705384-5185137a7f0f?auto=format&fit=crop&w=800&q=80" alt="Harbor Road Bridge Retrofit" loading="lazy"><div class="pf-body"><span class="tag t-pend">Ongoing</span><h3>Harbor Road Bridge Retrofit</h3><p>Coastal highway &middot; Infrastructure</p><div class="meter lt"><i style="width:55%"></i></div><small>55% complete</small></div></article>
            <article class="pf" data-cat="residential"><img src="https://images.unsplash.com/photo-1503387762-592deb58ef4e?auto=format&fit=crop&w=800&q=80" alt="Hillcrest Residences" loading="lazy"><div class="pf-body"><span class="tag t-no">Planned</span><h3>Hillcrest Residences</h3><p>North hills &middot; Residential</p><div class="meter lt"><i style="width:12%"></i></div><small>12% complete</small></div></article>
        </div>
        <div style="text-align:center;margin-top:40px"><a class="btn" href="login.php">Log in to view all projects</a></div>
    </div>
</section>

<section class="sec" id="gallery" style="padding-top:0">
    <div class="container">
        <div class="sec-head"><h2>Life on site</h2><p class="lead">Sites, structures and handovers recorded in ARCHION.</p></div>
        <div class="mosaic">
            <figure class="m1"><svg class="art" aria-hidden="true"><use href="#s-tower"/></svg><img src="https://images.unsplash.com/photo-1486406146926-c627a92ad1ab?auto=format&fit=crop&w=1000&q=85" alt="Commercial Tower Wing A" onerror="this.remove()"><figcaption><small>Commercial</small>Commercial Tower Wing A</figcaption></figure>
            <figure class="m2"><svg class="art" aria-hidden="true"><use href="#s-warehouse"/></svg><img src="https://images.unsplash.com/photo-1581094288338-2314dddb7ece?auto=format&fit=crop&w=1000&q=85" alt="Logistics Hub Alpha" onerror="this.remove()"><figcaption><small>Industrial</small>Logistics Hub Alpha</figcaption></figure>
            <figure class="m3"><svg class="art" aria-hidden="true"><use href="#s-houses"/></svg><img src="https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?auto=format&fit=crop&w=1000&q=85" alt="Riverside Townhomes" onerror="this.remove()"><figcaption><small>Residential</small>Riverside Townhomes</figcaption></figure>
            <figure class="m4"><svg class="art" aria-hidden="true"><use href="#s-bridge"/></svg><img src="https://images.unsplash.com/photo-1589939705384-5185137a7f0f?auto=format&fit=crop&w=1000&q=85" alt="Harbor Road Bridge Retrofit" onerror="this.remove()"><figcaption><small>Infrastructure</small>Harbor Road Bridge Retrofit</figcaption></figure>
            <figure class="m5"><svg class="art" aria-hidden="true"><use href="#s-steel"/></svg><img src="https://images.unsplash.com/photo-1429497419816-9ca5cfb4571a?auto=format&fit=crop&w=1000&q=85" alt="Structural steel erection" onerror="this.remove()"><figcaption><small>On site</small>Structural steel erection</figcaption></figure>
            <figure class="m6"><svg class="art" aria-hidden="true"><use href="#s-plan"/></svg><img src="https://images.unsplash.com/photo-1503387762-592deb58ef4e?auto=format&fit=crop&w=1000&q=85" alt="Hillcrest Residences" onerror="this.remove()"><figcaption><small>Planned</small>Hillcrest Residences</figcaption></figure>
        </div>
    </div>
</section>

<section class="sec dark" id="workspace">
    <div class="container dark-grid">
        <div>
            <h2>One platform, three defined roles</h2>
            <p class="lead" style="margin-top:16px">Access is enforced on the server based on your database role (<code>admin</code>, <code>project_manager</code>, or <code>site_engineer</code>). Each role sees only what it needs: administrators run the system, project managers approve operations, and site engineers report from the field.</p>
            <div class="role-tabs" role="tablist" aria-label="Choose a database role">
                <button class="role-tab active" role="tab" aria-selected="true" data-role="admin">Administrator</button>
                <button class="role-tab" role="tab" aria-selected="false" data-role="project_manager">Project Manager</button>
                <button class="role-tab" role="tab" aria-selected="false" data-role="site_engineer">Site Engineer</button>
            </div>
            <div class="perm-grid" id="permGrid"></div>
        </div>
        <div class="dash" id="dash" aria-live="polite"></div>
    </div>
</section>

<section class="parallax" id="handover">
    <div class="container">
        <h2>From groundbreaking to handover.</h2>
        <div class="parallax-stats">
            <div><b>12</b><span>Active sites tracked live</span></div>
            <div><b>148</b><span>Crew members rostered</span></div>
            <div><b>100%</b><span>Of decisions in the audit trail</span></div>
        </div>
    </div>
</section>

<section class="sec" id="workflow"><i class="shape sh1" style="top:60px"></i>
    <div class="container">
        <div class="sec-head">
            <h2>How it works</h2>
            <p class="lead">Here is how a site submission moves from field entry to approval. Every step records who submitted, who reviewed, when it happened, and why.</p>
        </div>
        <div class="steps">
            <div class="step"><div><h3>Site engineer submits</h3><p>Logs a material request, expense claim, or progress report for an assigned project.</p></div><span class="tag t-pend">Pending</span></div>
            <div class="step"><div><h3>Project manager reviews</h3><p>Evaluates the submission against budget, schedule, and site needs with remarks.</p></div><span class="tag t-ok">Approved</span> <span class="tag t-no">Rejected</span></div>
            <div class="step"><div><h3>Inventory &amp; budgets update</h3><p>Approved material requests log an out transaction and deduct stock; expenses update spend.</p></div><span class="tag t-ok">Recorded</span></div>
            <div class="step"><div><h3>Logged in audit trail</h3><p>Every action, status change, and stock movement is recorded in the audit log.</p></div><span class="tag t-ok">Logged</span></div>
        </div>
    </div>
</section>

<section class="sec" id="values" style="background:var(--grey)">
    <div class="container">
        <div class="sec-head"><h2>What we build ARCHION around</h2></div>
        <div class="steps" style="grid-template-columns:repeat(3,1fr)">
            <div class="step"><div><span class="vi"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6l8-3zM9 12l2 2 4-4"/></svg></span><h3>Accountability</h3><p>Approvals record the reviewer, timestamp, and remarks. Site engineers cannot approve their own submissions.</p></div></div>
            <div class="step"><div><span class="vi"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 11h12v9H6zM8 11V8a4 4 0 0 1 8 0v3"/></svg></span><h3>Security</h3><p>Hashed passwords, session expiry, and server-side role checks across all three user roles.</p></div></div>
            <div class="step"><div><span class="vi"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM8 12l3 3 5-6"/></svg></span><h3>Accuracy</h3><p>Material transactions track every stock inflow and outflow while audit logs preserve history.</p></div></div>
        </div>
    </div>
</section>

<?php if (!empty($testimonials)): ?>
<section class="sec">
    <div class="container">
        <div class="sec-head"><h2>What our clients say</h2></div>
        <div class="steps" style="grid-template-columns:repeat(<?php echo min(3, count($testimonials)); ?>,1fr)">
        <?php foreach ($testimonials as $t): ?>
            <figure class="step"><blockquote>&ldquo;<?php echo htmlspecialchars($t['quote']); ?>&rdquo;</blockquote><figcaption><strong><?php echo htmlspecialchars($t['name']); ?></strong><br><small><?php echo htmlspecialchars($t['role']); ?></small></figcaption></figure>
        <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="cta" id="contact">
    <svg class="sky" style="z-index:1;color:rgba(198,232,107,.2)" aria-hidden="true"><use href="#s-skyline"/></svg>
    <img src="https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?auto=format&fit=crop&w=1600&q=80" alt="" loading="lazy">
    <div class="container">
        <h2>Ready to open your workspace?</h2>
        <p class="lead" style="color:#d8dfda;margin:14px auto 32px">Administrators, project managers, and site engineers sign in with their assigned credentials. Need Project Manager or Site Engineer access? Submit a request for administrator approval.</p>
        <div class="actions" style="justify-content:center">
            <a class="btn" href="login.php">Log in to your workspace <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
            <a class="btn ghost light" href="request_account.php">Request an account</a>
        </div>
        <p style="margin-top:22px;background:none">Questions? <a href="mailto:<?php echo $contactEmail; ?>" style="text-decoration:underline">Talk to us</a></p>
    </div>
</section>
</main>
<nav class="dots" aria-label="Page sections"><a href="#home" title="Home" aria-label="Home"></a><a href="#projects" title="Modules" aria-label="Modules"></a><a href="#site" title="Site" aria-label="Site"></a><a href="#about" title="About" aria-label="About"></a><a href="#numbers" title="Numbers" aria-label="Numbers"></a><a href="#collaborators" title="Collaborators" aria-label="Collaborators"></a><a href="#portfolio" title="Projects" aria-label="Projects"></a><a href="#gallery" title="Gallery" aria-label="Gallery"></a><a href="#workspace" title="Roles" aria-label="Roles"></a><a href="#workflow" title="How it works" aria-label="How it works"></a><a href="#values" title="Values" aria-label="Values"></a><a href="#contact" title="Contact" aria-label="Contact"></a></nav>
<a class="mobile-cta" href="login.php">Log in to your workspace</a>

<footer>
    <div class="container">
        <div class="foot">
            <div>
                <a href="index.php" class="logo light" style="display:flex"><b>A</b>ARCHION</a>
                <p>Building better projects through better information.</p>
            </div>
            <div>
                <h4>Navigate</h4>
                <a href="#home">Home</a>
                <a href="#projects">Modules</a>
                <a href="#about">About</a>
                <a href="#workflow">Workflow</a>
            </div>
            <div>
                <h4>Portals</h4>
                <a href="login.php">Administrator login</a>
                <a href="login.php">Project manager login</a>
                <a href="login.php">Site engineer login</a>
                <a href="request_account.php">Request an account</a>
                <a href="login.php">Audit log</a>
            </div>
            <div>
                <h4>Product</h4>
                <a href="#workspace">Roles</a>
                <a href="#projects">Projects</a>
                <a href="#projects">Materials &amp; Equipment</a>
            </div>
        </div>
        <div class="copy">© <?php echo $year; ?> ARCHION CWIMS. All rights reserved.</div>
    </div>
</footer>

<script type="module">
try {
  const THREE = await import('https://cdn.jsdelivr.net/npm/three@0.161.0/build/three.module.js');
  const canvas = document.getElementById('archionBuilding3D');
  if (!canvas) throw new Error('3D canvas unavailable');
  const host = canvas.parentElement;
  const scene = new THREE.Scene();
  scene.background = new THREE.Color('#2f2a26');
  const camera = new THREE.PerspectiveCamera(34, 1, 0.1, 100);
  camera.position.set(12, 10, 14);
  camera.lookAt(0, 4, 0);

  const renderer = new THREE.WebGLRenderer({canvas, antialias:true, alpha:false, powerPreference:'high-performance'});
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 1.5));
  renderer.shadowMap.enabled = true;
  renderer.shadowMap.type = THREE.PCFSoftShadowMap;
  renderer.outputColorSpace = THREE.SRGBColorSpace;

  const hemi = new THREE.HemisphereLight(0xf5e8d4, 0x4a3d30, 2.1); scene.add(hemi);
  const sun = new THREE.DirectionalLight(0xffe9c8, 3.1);
  sun.position.set(8,15,9); sun.castShadow=true;
  sun.shadow.mapSize.set(1024,1024);
  sun.shadow.bias=-0.0002;
  sun.shadow.normalBias=0.025;
  scene.add(sun);
  const fill = new THREE.DirectionalLight(0xd9b88a, 1.1); fill.position.set(-8,7,-7); scene.add(fill);

  const ground = new THREE.Mesh(new THREE.PlaneGeometry(30,30), new THREE.MeshStandardMaterial({color:0x3a332d,roughness:.95}));
  ground.rotation.x=-Math.PI/2; ground.position.y=-.08; ground.receiveShadow=true; scene.add(ground);
  const grid = new THREE.GridHelper(24,24,0x7a6a58,0x4a4037); grid.position.y=-.065; scene.add(grid);
  const model = new THREE.Group(); scene.add(model);

  const woodTex=(base,grain,vertical,seams)=>{
    const c=document.createElement('canvas'); c.width=c.height=256;
    const g=c.getContext('2d'); g.fillStyle=base; g.fillRect(0,0,256,256);
    for(let i=0;i<150;i++){
      const p=Math.random()*256, w=.5+Math.random()*1.8;
      g.strokeStyle=grain; g.globalAlpha=.06+Math.random()*.2; g.lineWidth=w;
      g.beginPath();
      for(let t=0;t<=256;t+=32){
        const o=p+Math.sin(t*.03+i)*2.5;
        vertical?(t?g.lineTo(o,t):g.moveTo(o,t)):(t?g.lineTo(t,o):g.moveTo(t,o));
      }
      g.stroke();
    }
    g.globalAlpha=.55; g.strokeStyle=grain; g.lineWidth=2;
    for(let k=0;k<seams;k++){const p=(k+.5)*256/seams; g.beginPath(); vertical?(g.moveTo(p,0),g.lineTo(p,256)):(g.moveTo(0,p),g.lineTo(256,p)); g.stroke();}
    const t=new THREE.CanvasTexture(c); t.colorSpace=THREE.SRGBColorSpace; t.anisotropy=4; return t;
  };
  const concrete = new THREE.MeshStandardMaterial({map:woodTex('#d8b98a','#a9835a',false,4),roughness:.7,metalness:0});
  const edge = new THREE.MeshStandardMaterial({map:woodTex('#b98a52','#7d5630',true,0),roughness:.62,metalness:0});
  const beamMat = new THREE.MeshStandardMaterial({map:woodTex('#5b3d28','#3b2a1e',false,0),roughness:.6,metalness:0});
  const stone = new THREE.MeshStandardMaterial({color:0xcfc6b6,roughness:.85});
  const glass = new THREE.MeshStandardMaterial({color:0xb8a98f,roughness:.28,metalness:.12,transparent:true,opacity:.7});
  const accent = new THREE.MeshStandardMaterial({color:0x9a7447,roughness:.45,metalness:.35});
  const dark = new THREE.MeshStandardMaterial({map:woodTex('#3b2a1e','#241812',true,0),roughness:.75});
  const makeBox=(w,h,d,mat,x,y,z,parent=model)=>{
    const m=new THREE.Mesh(new THREE.BoxGeometry(w,h,d),mat);
    m.position.set(x,y,z); m.castShadow=true; m.receiveShadow=true; parent.add(m); return m;
  };

  makeBox(7.8,.35,6.2,stone,0,.08,0);
  const coreSections=[];
  for(let f=0;f<8;f++){
    const core=makeBox(2.05,1.02,1.65,dark,-.3,.79+f*1.02,-.1);
    coreSections.push(core);
  }
  const floors=[];
  for(let f=0;f<8;f++){
    const level=new THREE.Group(); level.position.y=.28+f*1.02; model.add(level); floors.push(level);
    makeBox(7.2,.18,5.6,concrete,0,0,0,level);
    for(const x of [-3.25,3.25]) for(const z of [-2.45,2.45]) makeBox(.22,1.02,.22,edge,x,.5,z,level);
    for(const z of [-2.45,0,2.45]) makeBox(6.75,.2,.16,beamMat,0,-.19,z,level);
    for(const x of [-3.25,-1.1,1.1,3.25]) makeBox(.16,.2,5.1,beamMat,x,-.19,0,level);
    for(const x of [-2.15,-.95,.95,2.15]){
      makeBox(.035,.62,.045,glass,x,.47,2.78,level);
      makeBox(.035,.62,.045,glass,x,.47,-2.78,level);
    }
    makeBox(6.45,.1,.12,beamMat,0,.78,2.65,level);
    makeBox(6.45,.1,.12,beamMat,0,.78,-2.65,level);
  }

  const crane=new THREE.Group(); model.add(crane);
  makeBox(.22,8.8,.22,accent,4.7,4.5,-.3,crane);
  makeBox(5.6,.18,.2,accent,2.2,8.9,-.3,crane);
  makeBox(1.4,.15,.2,dark,5.1,8.9,-.3,crane);
  for(let i=0;i<5;i++) makeBox(.06,1.45,.06,edge,4.7+i*.18,8.0,-.3,crane);
  makeBox(.055,1.4,.055,edge,2.9,8.1,-.3,crane);
  const hook=new THREE.Group(); hook.position.set(1.6,8.75,-.3); crane.add(hook);
  const cable=new THREE.Mesh(new THREE.CylinderGeometry(.018,.018,1.15,8),dark); cable.position.y=-.62; hook.add(cable);
  makeBox(.28,.16,.28,accent,0,-1.22,0,hook);
  const completed=new THREE.Group(); model.add(completed);
  makeBox(7.35,.22,5.75,accent,0,8.55,0,completed);

  const stageInfo={
    12:['Foundation & core','Ground works and the first structural elements are established.'],
    41:['Lower floors rising','The lower building frame is progressing with columns and floor plates.'],
    62:['Mid-rise structure','More levels are complete and the building silhouette is becoming clear.'],
    78:['Structural frame','The main timber frame is rising. CLT floor panels, glulam posts and beams and the central timber core are taking shape.'],
    100:['Project completion','The full building mass and finished roofline are shown in this illustrative completion view.']
  };
  const stageKeys=[12,41,62,78,100];
  let targetRotation=-.45, dragging=false, lastX=0, currentTime=78, playing=false, lastFrame=0;
  let lastRenderedPercent=-1, lastStageKey=-1, lastLabelWeek=-1, lastLabelKey=-1;
  const timeSlider=document.getElementById('archion4DTime');
  const playButton=document.getElementById('archion4DPlay');
  const status=document.getElementById('archion4DStatus');
  const timeLabel=document.getElementById('archion4DTimeLabel');
  const speedSelect=document.getElementById('archion4DSpeed');

  canvas.addEventListener('pointerdown',e=>{
    dragging=true; lastX=e.clientX;
    if(canvas.setPointerCapture) canvas.setPointerCapture(e.pointerId);
  });
  canvas.addEventListener('pointermove',e=>{
    if(!dragging)return;
    targetRotation+=(e.clientX-lastX)*.006;
    lastX=e.clientX;
  });
  const releaseDrag=()=>{dragging=false};
  canvas.addEventListener('pointerup',releaseDrag);
  canvas.addEventListener('pointercancel',releaseDrag);
  canvas.addEventListener('lostpointercapture',releaseDrag);

  function setStage(value, syncSlider=true, forceUi=false){
    const pct=Math.max(0,Math.min(100,Number(value)||0));
    currentTime=pct;
    const build=pct/100*floors.length;

    floors.forEach((g,i)=>{
      const amount=Math.max(0,Math.min(1,build-i));
      g.visible=amount>0.001;
      g.scale.y=Math.max(.001,amount);
    });
    coreSections.forEach((g,i)=>{
      const amount=Math.max(0,Math.min(1,build-i));
      g.visible=amount>0.001;
      g.scale.y=Math.max(.001,amount);
      g.position.y=.28+i*1.02+.51*amount;
    });
    completed.visible=pct>=99.5;
    crane.visible=pct>1;
    hook.position.y=8.75-(pct/100)*2.2;

    const key=stageKeys.reduce((a,b)=>Math.abs(b-pct)<Math.abs(a-pct)?b:a,12);
    const rounded=Math.round(pct);
    if(forceUi || rounded!==lastRenderedPercent){
      const info=stageInfo[key];
      document.getElementById('archion3DStageTitle').textContent=pct<12?'Site preparation':info[0];
      document.getElementById('archion3DStageCopy').textContent=pct<12?'Site setup, excavation and foundation works are underway.':info[1];
      document.getElementById('archion3DPercent').textContent=rounded+'%';
      document.querySelector('#archion3DProgress span').style.width=pct+'%';
      document.getElementById('archion3DProgress').setAttribute('aria-valuenow',rounded);
      if(syncSlider)timeSlider.value=rounded;
      lastRenderedPercent=rounded;
    }
    if(forceUi || key!==lastStageKey){
      document.getElementById('archion3DStageCount').textContent='Stage '+(stageKeys.indexOf(key)+1)+' of 5';
      document.querySelectorAll('#archion-3d-progress [data-stage]').forEach(b=>{
        const active=Number(b.dataset.stage)===key;
        b.classList.toggle('active',active);
        b.setAttribute('aria-pressed',active?'true':'false');
      });
      lastStageKey=key;
    }
    const week=Math.max(1,Math.round(1+(pct/100)*47));
    if(forceUi || week!==lastLabelWeek || key!==lastLabelKey){
      timeLabel.textContent='Week '+week+' · '+(pct<12?'Site preparation':stageInfo[key][0]);
      status.textContent=(playing?'Playing':'Paused')+' · Week '+week;
      lastLabelWeek=week;
      lastLabelKey=key;
    }
  }

  function stopPlayback(){
    playing=false;
    playButton.textContent='▶ Play timeline';
    playButton.setAttribute('aria-pressed','false');
    status.textContent=status.textContent.replace(/^Playing/,'Paused');
    setStage(currentTime,false,true);
  }
  playButton.addEventListener('click',()=>{
    if(playing){stopPlayback();return;}
    if(currentTime>=100)setStage(0,true,true);
    playing=true;
    playButton.textContent='Ⅱ Pause timeline';
    playButton.setAttribute('aria-pressed','true');
    setStage(currentTime,false,true);
    lastFrame=0;
  });
  document.getElementById('archion4DReset').addEventListener('click',()=>{
    stopPlayback(); setStage(0,true,true);
  });
  timeSlider.addEventListener('input',e=>{
    stopPlayback(); setStage(e.target.value,true,true);
  });
  speedSelect.addEventListener('change',()=>{lastFrame=0});
  document.querySelectorAll('#archion-3d-progress [data-stage]').forEach(b=>
    b.addEventListener('click',()=>{stopPlayback();setStage(b.dataset.stage,true,true)})
  );

  setStage(78,true,true);
  const resize=()=>{
    const w=host.clientWidth,h=host.clientHeight;
    if(!w||!h)return;
    renderer.setSize(w,h,false);
    camera.aspect=w/h;
    camera.updateProjectionMatrix();
    renderer.render(scene,camera);
  };
  const resizeObserver=new ResizeObserver(resize);
  resizeObserver.observe(host);
  window.addEventListener('orientationchange',resize,{passive:true});
  resize();

  function animate(now=0){
    requestAnimationFrame(animate);
    const delta=lastFrame?Math.min((now-lastFrame)/1000,.05):0;
    lastFrame=now;
    if(playing){
      const next=currentTime+delta*7.5*Number(speedSelect.value||1);
      if(next>=100){
        setStage(100,true,true);
        playing=false;
        playButton.textContent='▶ Play timeline';
        playButton.setAttribute('aria-pressed','false');
        status.textContent='Paused · Week 48';
      }else{
        setStage(next,true,false);
      }
    }
    const rotationEase=1-Math.exp(-12*delta);
    model.rotation.y+=(targetRotation-model.rotation.y)*rotationEase;
    renderer.render(scene,camera);
  }
  animate();
} catch (error) {
  const fallback=document.getElementById('archion3DFallback');
  if(fallback) fallback.style.display='flex';
  console.warn('ARCHION 3D preview unavailable:',error);
}
</script>

<script>
const menuToggle=document.getElementById('menuToggle'),navLinks=document.getElementById('navLinks');
menuToggle.addEventListener('click',()=>{navLinks.classList.toggle('active');menuToggle.textContent=navLinks.classList.contains('active')?'✕':'☰'});
navLinks.querySelectorAll('a').forEach(a=>a.addEventListener('click',()=>{navLinks.classList.remove('active');menuToggle.textContent='☰'}));

const CHECK='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l4 4 10-10"/></svg>';

// Matches database `users.role` enum: 'admin', 'project_manager', 'site_engineer'
const ROLES={
  admin:{
    title:'Administrator dashboard (role: admin)',
    perms:[
      'Manage user accounts and roles',
      'Approve or reject account requests',
      'Create projects and assign managers',
      'Manage materials, equipment, and workers',
      'Send system-wide admin messages',
      'Inspect the complete audit log'
    ],
    stats:[['Active projects','12'],['System users','03'],['Account requests','02']],
    bars:[45,60,52,74,68,82,90],
    pct:68,
    items:[['Commercial Tower Wing A',78],['Logistics Hub Alpha',62]]
  },
  project_manager:{
    title:'Project manager workspace (role: project_manager)',
    perms:[
      'Manage assigned projects and budgets',
      'Approve or reject material requests',
      'Approve or reject project expenses',
      'Review and approve progress reports',
      'Create and manage work schedules',
      'Assign workers and site engineers'
    ],
    stats:[['Assigned projects','04'],['Pending reviews','07'],['Active tasks','11']],
    bars:[40,52,60,58,72,66,80],
    pct:71,
    items:[['Commercial Tower Wing A',78],['Warehouse Annex',41]]
  },
  site_engineer:{
    title:'Site engineer workspace (role: site_engineer)',
    perms:[
      'Submit daily progress reports',
      'Submit material requests for sites',
      'Log project expenses and receipts',
      'Update assigned work schedules',
      'Log equipment condition and maintenance',
      'View assigned site workers'
    ],
    stats:[['Assigned sites','02'],['Reports logged','09'],['Open requests','03']],
    bars:[35,48,62,55,70,64,76],
    pct:64,
    items:[['Logistics Hub Alpha',62],['Warehouse Annex',41]]
  }
};

function renderRole(role){
  const r=ROLES[role];
  document.getElementById('permGrid').innerHTML=r.perms.map(t=>`<div class="perm">${CHECK}<span>${t}</span></div>`).join('');
  document.getElementById('dash').innerHTML=`
    <div class="dash-title"><i></i><i></i><i></i><span>${r.title}</span></div>
    <div class="d-stats">${r.stats.map(s=>`<div class="d-stat"><small>${s[0]}</small><strong>${s[1]}</strong></div>`).join('')}</div>
    <div class="d-row">
      <div class="d-panel"><h4>Weekly activity</h4><div class="bars">${r.bars.map(h=>`<i style="height:${h}%"></i>`).join('')}</div><div class="days">${['M','T','W','T','F','S','S'].map(d=>`<span>${d}</span>`).join('')}</div></div>
      <div class="d-panel"><h4>Overall</h4><div class="donut" style="background:conic-gradient(var(--forest) ${r.pct*3.6}deg,#ddd 0)"><b>${r.pct}%</b></div></div>
    </div>
    <div class="d-panel"><h4>Site progress</h4>${r.items.map(i=>`<div class="prog"><div><span>${i[0]}</span><span>${i[1]}%</span></div><div><i style="width:${i[1]}%"></i></div></div>`).join('')}</div>`;
}
document.querySelectorAll('.role-tab').forEach(tab=>tab.addEventListener('click',()=>{
  document.querySelectorAll('.role-tab').forEach(t=>{t.classList.remove('active');t.setAttribute('aria-selected','false')});
  tab.classList.add('active');tab.setAttribute('aria-selected','true');renderRole(tab.dataset.role);
}));
renderRole('admin');

const collaboratorsExpanded=document.getElementById('collaboratorsExpanded');
const showCollaborators=document.getElementById('showAllCollaborators');
const closeCollaborators=document.getElementById('closeCollaborators');
function setCollaboratorsExpanded(expanded){
  if(!collaboratorsExpanded)return;
  collaboratorsExpanded.hidden=!expanded;
  showCollaborators?.setAttribute('aria-expanded',String(expanded));
  if(showCollaborators)showCollaborators.textContent=expanded?'−':('+'+(showCollaborators.dataset.count||''));
  if(expanded)collaboratorsExpanded.scrollIntoView({behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth',block:'nearest'});
}
if(showCollaborators){
  showCollaborators.dataset.count=(showCollaborators.textContent||'').replace('+','').trim();
  showCollaborators.addEventListener('click',()=>setCollaboratorsExpanded(collaboratorsExpanded?.hidden));
}
closeCollaborators?.addEventListener('click',()=>setCollaboratorsExpanded(false));
document.querySelectorAll('[data-collab-open]').forEach(btn=>btn.addEventListener('click',()=>{
  setCollaboratorsExpanded(true);
  document.querySelectorAll('[data-collab-open]').forEach(item=>item.removeAttribute('aria-current'));
  btn.setAttribute('aria-current','true');
}));
document.querySelectorAll('img').forEach(i=>{const b=()=>i.classList.add('broken');i.complete&&!i.naturalWidth?b():i.addEventListener('error',b)});
document.querySelectorAll('.pin').forEach(p=>p.addEventListener('click',()=>{document.querySelectorAll('.pin').forEach(x=>x.classList.toggle('on',x===p));fcT.textContent=p.dataset.t;fcH.textContent=p.dataset.h;fcP.textContent=p.dataset.p}));

document.documentElement.classList.add('js');
const reduce=matchMedia('(prefers-reduced-motion:reduce)').matches;
const rv=[...document.querySelectorAll('.sec-head,.card,.pf,.step,.stat,.strip figure,.dash,.statement-in>*,.band-head,.filters,.focus-wrap,.mosaic figure')];
const pre=n=>n.dataset.pre.replace('&lt;','<');
function count(c){const n=c.querySelector('b'),to=+n.dataset.to,d=+n.dataset.dec,t0=performance.now();
 (function f(t){const p=reduce?1:Math.min((t-t0)/1400,1);n.textContent=pre(n)+(to*(1-Math.pow(1-p,3))).toFixed(d)+n.dataset.suf;if(p<1)requestAnimationFrame(f)})(t0);
 c.querySelector('.meter i').style.width=c.dataset.w}
document.querySelectorAll('.stat b').forEach(n=>n.textContent=pre(n)+(0).toFixed(+n.dataset.dec)+n.dataset.suf);
const ob=new IntersectionObserver(es=>es.forEach(e=>{if(!e.isIntersecting)return;e.target.classList.add('in');ob.unobserve(e.target);if(e.target.classList.contains('stat'))count(e.target)}),{threshold:.15});
rv.forEach(el=>{el.classList.add('rv');el.style.transitionDelay=Math.min([...el.parentNode.children].indexOf(el),5)*80+'ms';ob.observe(el)});
document.querySelectorAll('.filters button').forEach(b=>b.addEventListener('click',()=>{document.querySelectorAll('.filters button').forEach(x=>x.classList.toggle('active',x===b));document.querySelectorAll('.pf').forEach(c=>c.hidden=!(b.dataset.f==='all'||c.dataset.cat===b.dataset.f))}));
const dotLinks=document.querySelectorAll('.dots a');
const so=new IntersectionObserver(es=>es.forEach(e=>{if(e.isIntersecting)dotLinks.forEach(a=>a.classList.toggle('on',a.getAttribute('href')==='#'+e.target.id))}),{rootMargin:'-45% 0px -50% 0px'});
document.querySelectorAll('main section[id]').forEach(x=>so.observe(x));
</script>
</body>
</html>
```[cite: 1, 2]