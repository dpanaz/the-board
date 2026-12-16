<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}"><title>The Board | Administration</title>
<style>
body{background:#121820;color:#f5efe5;font:16px system-ui,sans-serif;max-width:850px;margin:30px auto;padding:18px}a{color:#e1c18a}section{background:#202b35;padding:20px;border-radius:10px;margin:18px 0}input,button{font:inherit;padding:10px;border-radius:5px}input{background:#111820;border:1px solid #64717b;color:white;max-width:100%;width:330px}button{background:#b99a61;border:0;cursor:pointer}button+button{margin-left:8px}.member{border-top:1px solid #59636c;padding:14px 0}small{color:#bfc9ce}#status{min-height:24px}
body{max-width:1100px}select{font:inherit;padding:8px;background:#111820;color:white;border:1px solid #64717b;border-radius:5px}.filters{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;font-size:14px}td,th{text-align:left;padding:12px 8px;border-bottom:1px solid #59636c}td{overflow-wrap:anywhere}button:disabled{opacity:.5}#member-search{width:240px}
</style><link rel="icon" href="/board-icon.svg?v=2" type="image/svg+xml"></head><body>
<a href="{{ route('board.home') }}">Back to The Board</a><h1>Board administration</h1>
<p>Invitations are private. New members must be approved before accessing the community.</p>
<p id="status" role="status" aria-live="polite"></p>
<section><h2>Invite a business owner</h2><form id="invite"><label>Email address <input name="email" type="email" required></label><button type="submit">Send invitation</button></form>
<div id="invite-result"></div></section>
<section><h2>Pending approvals</h2><div id="pending">Loading…</div></section>
<section id="user-management"><h2>User Management <span id="user-count"></span></h2><div class="filters"><input id="member-search" placeholder="Search name, email or company" aria-label="Search users"><select id="role-filter" aria-label="Filter role"><option value="">All roles</option><option>member</option><option>admin</option><option>super_admin</option></select><select id="status-filter" aria-label="Filter status"><option value="">All statuses</option><option>active</option><option>pending</option><option>rejected</option><option>suspended</option></select><button type="button" id="export-users">Export CSV</button></div><div class="table-wrap"><table><thead><tr><th>Name / company</th><th>Email</th><th>Role</th><th>Status</th><th>Joined</th><th>Action</th></tr></thead><tbody id="user-rows"></tbody></table></div></section>
<script>
const csrf=document.querySelector('meta[name="csrf-token"]').content;
const status=document.getElementById('status');
async function api(url,method='GET',data){
 const response=await fetch(url,{method,headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},body:data?JSON.stringify(data):undefined});
 let result={};
 try{result=await response.json();}catch(error){throw new Error(response.status===419?'Session expired — refresh the page and try again.':'Request failed ('+response.status+')');}
 if(!response.ok)throw new Error(result.message||'Request failed');
 return result;
}
async function apiPages(url){
 let rows=[], next=url, guard=0;
 while(next && guard<50){
  guard++;
  const page=await api(next);
  rows.push(...(page.data||[]));
  if(!page.next_page_url) break;
  const parsed=new URL(page.next_page_url, location.origin);
  const nextUrl=parsed.pathname+parsed.search;
  if(nextUrl===next) break;
  next=nextUrl;
 }
 return rows;
}
async function loadPending(){
 const rows=await apiPages('/api/admin/pending');const root=document.getElementById('pending');root.replaceChildren();
 if(!rows.length){root.textContent='No pending members.';return}
 for(const member of rows){
 const row=document.createElement('div');row.className='member';
 const heading=document.createElement('p');heading.textContent=member.name+' ('+member.email+')';row.append(heading);
 for(const [label,value] of [['Approve','active'],['Reject','rejected']]){
 const button=document.createElement('button');button.textContent=label;
 button.onclick=async()=>{if(!confirm(label+' '+member.name+'?'))return;try{await api('/api/admin/members/'+member.id,'PATCH',{status:value});status.textContent='Membership updated.';await Promise.all([loadPending(),loadUsers()])}catch(error){status.textContent=error.message}};
 row.append(button)
 }root.append(row)
 }
}
document.getElementById('invite').onsubmit=async event=>{
 event.preventDefault();const form=event.currentTarget;const button=form.querySelector('button');button.disabled=true;
 const email=new FormData(form).get('email');
 try{
 const result=await api('/api/admin/invitations','POST',{email});form.reset();
 const root=document.getElementById('invite-result');root.replaceChildren();
 const note=document.createElement('p');note.textContent=result.email_sent?'Invitation email sent.':'Email could not be sent; securely share this invitation link:';root.append(note);
 const input=document.createElement('input');input.readOnly=true;input.value=result.invitation_url;input.setAttribute('aria-label','Invitation link');root.append(input);
 status.textContent='Invitation created.';
 }catch(error){status.textContent=error.message}
 finally{button.disabled=false}
};
const viewerId=@json(auth('board')->id());
const viewerRole=@json(auth('board')->user()->role);
let users=[];
function filteredUsers(){
 const q=document.getElementById('member-search').value.trim().toLowerCase(),role=document.getElementById('role-filter').value,state=document.getElementById('status-filter').value;
 return users.filter(u=>(!role||u.role===role)&&(!state||u.status===state)&&[u.name,u.email,u.company].some(v=>String(v||'').toLowerCase().includes(q)));
}
function renderUsers(){
 const root=document.getElementById('user-rows');root.replaceChildren();const visible=filteredUsers();
 document.getElementById('user-count').textContent='('+visible.length+' of '+users.length+')';
 for(const u of visible){
  const row=document.createElement('tr');
  function cell(value){const td=document.createElement('td');td.textContent=value??'';row.append(td);return td}
  cell(u.name+(u.company?' · '+u.company:''));cell(u.email);
  const locked=Number(u.id)===Number(viewerId)||u.role==='super_admin'||(u.role==='admin'&&viewerRole!=='super_admin');
  function selectCell(values,current,label){const td=cell('');const select=document.createElement('select');select.setAttribute('aria-label',label+' for '+u.name);for(const value of values){const option=document.createElement('option');option.value=value;option.textContent=value;select.append(option)}select.value=current;select.disabled=locked;td.append(select);return select}
  const role=selectCell(u.role==='super_admin'?['super_admin']:['member','admin'],u.role,'Role');
  const state=selectCell(['active','pending','rejected','suspended'],u.status,'Status');
  cell(String(u.created_at||'').slice(0,10));const action=cell('');const save=document.createElement('button');save.type='button';save.textContent='Save';save.disabled=locked;action.append(save);
  save.onclick=async()=>{if(!confirm('Update access for '+u.email+'?'))return;save.disabled=true;try{await api('/api/admin/members/'+u.id+'/access','PATCH',{role:role.value,status:state.value});status.textContent='User updated.';await Promise.all([loadUsers(),loadPending()])}catch(error){status.textContent=error.message;save.disabled=false}};
  root.append(row);
 }
}
async function loadUsers(){users=await api('/api/admin/members');renderUsers()}
for(const id of ['member-search','role-filter','status-filter'])document.getElementById(id).addEventListener('input',renderUsers);
document.getElementById('export-users').onclick=()=>{
 const fields=['id','name','email','company','role','status','created_at'];
 const escapeCsv=value=>{let v=String(value??'');if(/^[\t\r\n ]*[=+\-@]/.test(v))v="'"+v;return '"'+v.replaceAll('"','""')+'"'};
 const csv=[fields.join(','),...filteredUsers().map(u=>fields.map(k=>escapeCsv(u[k])).join(','))].join('\r\n');
 const url=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}));const link=document.createElement('a');link.href=url;link.download='nbtx-users.csv';link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
};
Promise.all([loadPending(),loadUsers()]).catch(error=>status.textContent=error.message);
</script></body></html>
