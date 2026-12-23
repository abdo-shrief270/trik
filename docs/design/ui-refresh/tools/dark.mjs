// Dark theme: every colour in a finished screen mapped by what it paints (surface, text, line), so dark always follows light.
const X={bg:{'#eceaf5':'#eceaf5','#ffffff':'#181724','#fafafb':'#12111b','#f7f6f2':'#12111b','#f3f4f6':'#23222f','#f0f1f3':'#272635','#f1f2f4':'#23222f','#e5e7eb':'#2d2c3b','#efedfe':'#2b2654','#f6f5ff':'#201d3b','#4f3bf0':'#5b48f5','#e6f4ec':'#14301f','#fff4db':'#382b0d','#fdecea':'#401a17','#fff8db':'#2e2912','#14121f':'#08070d','#1f2328':'#34333f','#2d2850':'#2d2850','#b8f25b':'#b8f25b','#d92d20':'#d92d20','#b42318':'#c22f22','#1a9e55':'#2bb566','#146c3f':'#2a9a5e','#b8bdc6':'#6d6b7e','#c9cdd4':'#4a4859','#d9dce1':'#3a3949','#cbc4fb':'#5a4fb0'},
 fg:{'#14121e':'#14121e','#ffffff':'#ffffff','#1f2328':'#eceaf4','#14121f':'#eceaf4','#3f4650':'#cbc9d8','#5f6673':'#a5a3b8','#4f3bf0':'#a69bff','#3b2bc4':'#b9b0ff','#146c3f':'#74d99f','#1a9e55':'#4fce86','#7a4f00':'#f2c76e','#b42318':'#ff9d93','#b8bdc6':'#6d6b7e'},
 ln:{'#ffffff':'#181724','#e5e7eb':'#2b2a38','#f0f1f3':'#252432','#d9dce1':'#3d3b4d','#dcd8fd':'#40397a','#cbc4fb':'#4d4590','#f3e3a0':'#5a4f1f','#4f3bf0':'#8172ff','#b8bdc6':'#5b596c','#fafafb':'#12111b','#1f2328':'#8d8ba0','#14121f':'#08070d'}}
const hsl=h=>{const[r,g,b]=[1,3,5].map(i=>parseInt(h.slice(i,i+2),16)/255),M=Math.max(r,g,b),m=Math.min(r,g,b),l=(M+m)/2,d=M-m;let H=0,S=0;if(d){S=d/(1-Math.abs(2*l-1));H=M===r?((g-b)/d+6)%6:M===g?(b-r)/d+2:(r-g)/d+4}return[H*60,S,l,d]}
const hex=(H,S,l)=>{const a=S*Math.min(l,1-l),f=n=>{const k=(n+H/30)%12;return Math.round(255*(l-a*Math.max(-1,Math.min(k-3,9-k,1)))).toString(16).padStart(2,'0')};return'#'+f(0)+f(8)+f(4)}
const norm=c=>{c=c.toLowerCase();return c.length===4?'#'+[...c.slice(1)].map(x=>x+x).join(''):c}
export const map=(kind,c)=>{c=norm(c);if(X[kind][c])return X[kind][c];const[H,S,l,d]=hsl(c),n=d<.09
 if(kind==='fg'){if(l>.82||(n&&l>.7))return c;if(n)return hex(H||250,.08,Math.min(.93,1-l*.82));return l>.66?c:hex(H,Math.min(.95,S*.95),.74)}
 if(kind==='ln'){if(n)return l>.75?hex(250,.14,.2+(1-l)*.5):l<.3?'#8d8ba0':'#5b596c';return l>.75?hex(H,Math.min(.45,S),.3):hex(H,S,Math.max(l,.6))}
 if(n)return l>.78?hex(250,.16,.1+(1-l)*1.1):l<.25?'#2b2a38':hex(250,.09,Math.max(.32,1-l));if(l>.8)return hex(H,Math.min(.5,S*.6),.17);if(l>.62)return hex(H,Math.min(.6,S*.7),.46);return c}
const C='#[0-9a-fA-F]{6}\\b|#[0-9a-fA-F]{3}\\b',all=new RegExp(C,'g')
const css=t=>t.replace(/([\w-]+)(\s*:\s*)([^;{}"]*#[0-9a-fA-F]{3,6}[^;{}"]*)/g,(m,p,s,v)=>{p=p.toLowerCase();const k=/^(color|caret-color|-webkit-text-fill-color)$/.test(p)?'fg':/^(border|outline|column-rule|text-decoration|stroke)/.test(p)?'ln':p==='box-shadow'?'sh':/^(background|fill)/.test(p)?'bg':null;if(!k)return m;return p+s+v.replace(all,c=>k==='sh'?(/inset/.test(v)?map('ln',c):map('ln',c)):map(k,c))})
const unrgb=t=>t.replace(/rgb\((\d+), (\d+), (\d+)\)/g,(m,a,b,c)=>'#'+[a,b,c].map(x=>(+x).toString(16).padStart(2,'0')).join('').toUpperCase())
export function dark(h){h={css:h.css,body:unrgb(h.body)}; // h: {css, body}
 const keep=[];const hold=s=>{keep.push(s);return`\u0001${keep.length-1}\u0002`}
 let b=h.body.replace(/<svg role="img" aria-label="Trik"[\s\S]*?<\/svg>/g,hold)          // the logo
  .replace(/<span class="chip trik"[^>]*>(?:\s*<svg[\s\S]*?<\/svg>)?/g,m=>hold(m.replace(/^<span class="chip trik"/,'<span class="chip trik" data-l=""')))
  .replace(/<([a-z]+)([^>]*(?:background|background-color):\s*#(?:b8f25b)[^>]*)>/gi,m=>hold(m))
  .replace(/<svg[^>]*data-art[\s\S]*?<\/svg>/g,hold)
  .replace(/<svg(?:(?!<\/svg>)[\s\S])*<\/svg>/g,m=>((m.match(/fill="#/g)||[]).length>9&&/<(polygon|path|g)/.test(m)&&!/<text|<rect[^>]*height/.test(m))?hold(m):m) // 3D drawings keep their light
 b=b.replace(/<(button|a)([^>]*?)background: #(?:14121F|1F2328)([^"]*?)color: #(?:fff|FFFFFF|ffffff)\b/g,'<$1$2background: #ECEAF5$3color: #14121E').replace(/<(button|a)([^>]*?)color: #(?:fff|FFFFFF)\b([^"]*?)background: #(?:14121F|1F2328)\b/g,'<$1$2color: #14121E$3background: #ECEAF5')
 b=b.replace(/style="([^"]*)"/g,(m,s)=>`style="${css(s)}"`).replace(/<text([^>]*?)fill="(#[0-9a-fA-F]{3,6})"/g,(m,a,c)=>`<text${a}fill="${map('fg',c)}"`).replace(/<(?!text)([a-z]+)([^>]*?)\bfill="(#[0-9a-fA-F]{3,6})"/g,(m,t,a,c)=>{const[,,l,d]=hsl(norm(c));return`<${t}${a}fill="${map(l<.45&&d<.12?'fg':'bg',c)}"`}).replace(/\bstroke="(#[0-9a-fA-F]{3,6})"/g,(m,c)=>{const[,,l]=hsl(norm(c));return`stroke="${norm(c)==='#ffffff'?c:map(l>.8?'ln':'fg',c)}"`})
 b=b.replace(/\u0001(\d+)\u0002/g,(m,i)=>keep[i]).replace(/\u0001(\d+)\u0002/g,(m,i)=>keep[i])
 return{css:css(h.css.replace(/\.trik\s*\{[^}]*\}/g,''))+'\n.trik{background:#B8F25B;color:#14121F}.app{background:#181724}input,textarea{color:#eceaf4!important;background-color:transparent!important}input::placeholder,textarea::placeholder{color:#8f8da3!important;opacity:1}:host{color-scheme:dark}',body:b}}
