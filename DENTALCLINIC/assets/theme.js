(function(){
  var path=window.location.pathname.toLowerCase();
  var portal=path.indexOf('/admin/')!==-1||path.indexOf('/dentist/')!==-1||path.indexOf('/receptionist/')!==-1?'admin':path.indexOf('/patient/')!==-1?'patient':'site';
  var storageKey='dental-clinic-theme-'+portal;
  var saved=portal==='patient'?'light':(localStorage.getItem(storageKey)||(portal==='admin'?localStorage.getItem('smileware-theme'):'light')||'light');
  document.documentElement.setAttribute('data-theme',saved);
  function sync(){
    var dark=document.documentElement.getAttribute('data-theme')==='dark';
    document.querySelectorAll('[data-theme-toggle]').forEach(function(el){el.checked=dark;el.setAttribute('aria-checked',dark?'true':'false');});
    document.querySelectorAll('[data-theme-label]').forEach(function(el){el.textContent=dark?'Dark mode is on':'Light mode is on';});
    document.querySelectorAll('.portal-theme-toggle').forEach(function(el){el.textContent=dark?'☀':'◐';el.setAttribute('aria-label',dark?'Switch to light mode':'Switch to dark mode');el.title=dark?'Switch to light mode':'Switch to dark mode';});
  }
  window.SmileWareTheme={
    set:function(mode){if(portal==='patient')mode='light';var value=mode==='dark'?'dark':'light';document.documentElement.setAttribute('data-theme',value);localStorage.setItem(storageKey,value);if(portal==='admin')localStorage.setItem('smileware-theme',value);sync();},
    toggle:function(){if(portal==='patient')return;this.set(document.documentElement.getAttribute('data-theme')==='dark'?'light':'dark');}
  };
  function addPortalToggle(){
    if(portal==='site'||portal==='patient')return;
    if(portal==='admin'&&document.querySelector('.theme-icon-btn'))return;
    var button=document.createElement('button');button.type='button';button.className='portal-theme-toggle';button.textContent='◐';button.onclick=function(){window.SmileWareTheme.toggle();};
    if(portal==='admin'){
      var actions=document.querySelector('.admin-top-actions');
      if(actions){actions.appendChild(button);return;}
    }
    button.classList.add('portal-theme-floating');document.body.appendChild(button);
  }
  document.addEventListener('DOMContentLoaded',function(){addPortalToggle();sync();});
})();
