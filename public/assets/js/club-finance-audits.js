(function(){
  'use strict';
  var search=document.querySelector('[data-ca-search]');
  var clubFilter=document.querySelector('[data-ca-club-filter]');
  var appliedClub='';
  function filterAudits(){
    var q=search ? search.value.trim().toLowerCase() : '';
    document.querySelectorAll('.ca-page [role="tabpanel"]').forEach(function(panel){
      var rows=Array.from(panel.querySelectorAll('[data-ca-row]'));
      var count=0;
      rows.forEach(function(row){
        var text=(row.dataset.caRow+" "+row.textContent).toLowerCase();
        var textMatches=q.split(/\s+/).every(function(term){return text.includes(term);});
        var ok=textMatches&&(!appliedClub||row.dataset.caClubName===appliedClub);
        row.dataset.filterMatch=String(ok);
        row.hidden=!ok;
        if(ok)count++;
      });
      var label=panel.querySelector('[data-ca-count]');if(label)label.textContent=count+(count===1?' record':' records');
      var empty=panel.querySelector('[data-ca-empty]');if(empty)empty.hidden=count>0;
      var table=panel.querySelector('[data-ca-list-table]');if(table)table.hidden=count===0;
      var badge=document.querySelector('[data-tab-count="'+panel.dataset.tab+'"]');if(badge)badge.textContent=count;
    });
    if(window.ynPager)window.ynPager.update();
    document.dispatchEvent(new Event('divisional:filtered'));
  }
  if(search){
    search.addEventListener('input',filterAudits);
    var apply=document.querySelector('[data-ca-apply]'),reset=document.querySelector('[data-ca-reset]');
    if(apply&&clubFilter)apply.addEventListener('click',function(){appliedClub=clubFilter.value;filterAudits();});
    if(reset)reset.addEventListener('click',function(){search.value='';if(clubFilter)clubFilter.value='';appliedClub='';filterAudits();});
    filterAudits();
  }
  // The global Start Audit opens an empty selector; row actions preselect their own club.
  document.querySelectorAll('[data-modal-open="ca-start"]').forEach(function(b){
    b.addEventListener('click',function(){
      var select=document.getElementById('ca-club');
      if(select)select.value=b.dataset.caClub||'';
    });
  });
  document.querySelectorAll('[data-ca-review]').forEach(function(form){
    var amount=form.querySelector('[data-ca-amount]'),missing=form.querySelector('[data-ca-missing]'),display=form.querySelector('[data-ca-difference]'),notes=form.querySelector('textarea');if(!amount||!missing||!display)return;
    function cents(v){if(!/^\d{1,13}(\.\d{1,2})?$/.test(v))return null;var parts=v.split('.');return Number(parts[0])*100+Number((parts[1]||'').padEnd(2,'0'));}
    function update(){
      amount.disabled=missing.checked;amount.required=!missing.checked;
      var a=cents(amount.value),b=cents(amount.dataset.book),diff=a===null||b===null?null:b-a;
      notes.required=missing.checked||(diff!==null&&diff!==0);
      display.textContent=missing.checked?'Difference: not verifiable':diff===null?'Difference: enter a valid receipt amount':'Difference: LKR '+(diff/100).toLocaleString('en-LK',{minimumFractionDigits:2,maximumFractionDigits:2});
      display.classList.toggle('ca-difference',!missing.checked&&diff!==null&&diff!==0);
      display.classList.toggle('ca-matched',!missing.checked&&diff===0);
    }
    var confirmed=form.querySelector('[name=confirmed]');function changed(){if(confirmed)confirmed.checked=false;update();}
    amount.addEventListener('input',changed);missing.addEventListener('change',changed);notes.addEventListener('input',changed);
    var modal=form.closest('.dw-modal');if(modal)new MutationObserver(function(){if(modal.hidden){form.reset();update();}}).observe(modal,{attributes:true,attributeFilter:['hidden']});update();
  });
  document.querySelectorAll('[data-ca-inspect]').forEach(function(form){
    var decision=form.querySelector('[name=decision]'),notes=form.querySelector('textarea'),confirmed=form.querySelector('[name=confirmed]');
    if(!decision||!notes||!confirmed)return;
    function update(){
      notes.required=['flag','ledger','evidence'].includes(decision.value);
      var help=form.querySelector('[data-ca-decision-help]');
      if(help)help.textContent={confirm:'Confirm the Treasurer’s observations, even if a discrepancy remains.',flag:'Request a correction to the Treasurer’s audit input or explanation. This entry must be reviewed again.',ledger:'Confirm the recorded evidence and identify an actual ledger amount error. The existing ledger workflow handles financial correction.',evidence:'Confirm that the supporting evidence is missing or unreadable. No amount or financial posting is inferred.'}[decision.value]||'';
    }
    function changed(){confirmed.checked=false;update();}
    decision.addEventListener('change',changed);notes.addEventListener('input',changed);
    var modal=form.closest('.dw-modal');if(modal)new MutationObserver(function(){if(modal.hidden){form.reset();update();}}).observe(modal,{attributes:true,attributeFilter:['hidden']});update();
  });
  document.querySelectorAll('[data-ca-link-correction]').forEach(function(form){
    var checked=form.querySelector('[name=confirmed]'), select=form.querySelector('[name=replacement_id]'), preview=form.querySelector('[data-ca-correction-preview]');
    function update(){var url=select.options[select.selectedIndex].dataset.receiptUrl;preview.hidden=!url;if(url)preview.href=url;else preview.removeAttribute('href');}
    select.addEventListener('change',update);update();
    var modal=form.closest('.dw-modal');if(modal)new MutationObserver(function(){if(modal.hidden){form.reset();update();}}).observe(modal,{attributes:true,attributeFilter:['hidden']});
    form.querySelectorAll('select,textarea').forEach(function(field){field.addEventListener('input',function(){checked.checked=false;});field.addEventListener('change',function(){checked.checked=false;});});
  });
  if(window.ynPager)window.ynPager.update();
})();
