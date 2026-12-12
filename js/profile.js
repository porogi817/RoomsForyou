import {API} from './api.js';
import {currentUser,loginUrl} from './mock-auth.js';
const $=id=>document.getElementById(id);
const statuses={confirmed:'Подтверждено',pending:'Ожидает подтверждения',cancelled:'Отменено',completed:'Завершено'};
const money=v=>`${Number(v).toLocaleString('ru-RU',{maximumFractionDigits:2})} ₽`;
const date=v=>v.slice(0,10).split('-').reverse().join('.');
function el(tag,text,cls){const node=document.createElement(tag);if(text!==undefined)node.textContent=text;if(cls)node.className=cls;return node;}
function showError(e){$('profile-error').textContent=e.message;$('profile-error').hidden=false;}
async function cancel(id,button,refresh){
    if(!window.confirm('Отменить бронирование? Время снова станет доступным.'))return;
    button.disabled=true;try{await API.cancelBooking(id);await refresh();}catch(e){showError(e);button.disabled=false;}
}
function statusNode(b){return el('span',statuses[b.status]||'Неизвестно','account-status status-'+b.status);}
function card(b){
    const article=el('article',undefined,'account-order');
    const image=el('img');if(/^images\/[\w.-]+\.(jpg|jpeg|png|webp)$/i.test(b.image)){image.src=b.image;image.alt=b.object_name;article.append(image);}
    const info=el('div',undefined,'account-order-info');info.append(el('h3',b.object_name),el('p',b.booking_number),el('p',`${date(b.start_at)} · ${b.start_at.slice(11,16)}–${b.end_at.slice(11,16)} · ${b.guest_count} чел.`),statusNode(b));article.append(info);
    const actions=el('div',undefined,'account-actions');const link=el('a','Подробнее','btn btn-outline');link.href='booking-details.html?'+new URLSearchParams({id:String(b.id)});actions.append(el('strong',money(b.total_price)),link);
    if(b.can_cancel){const btn=el('button','Отменить','account-cancel');btn.type='button';btn.addEventListener('click',()=>cancel(b.id,btn,loadProfile));actions.append(btn);}article.append(actions);return article;
}
async function loadProfile(){
    const u=await API.getMe(),result=await API.getMyBookings($('status-filter').value);
    $('user-name').textContent=u.full_name;$('user-email').textContent=u.email;$('user-phone').textContent=u.phone;
    for(const k of ['total','active','cancelled','completed'])$('stat-'+k).textContent=result.statistics[k];
    $('booking-list').replaceChildren(...result.bookings.map(card));$('empty-bookings').hidden=result.bookings.length>0;$('profile-error').hidden=true;$('profile-content').hidden=false;
}
async function loadDetails(){
    const b=await API.getBooking(new URLSearchParams(location.search).get('id'));
    $('detail-name').textContent=b.object_name;$('detail-number').textContent=b.booking_number;$('detail-status').replaceChildren(statusNode(b));
    const rows=[['Дата',date(b.start_at)],['Начало',b.start_at.slice(11,16)],['Окончание',b.end_at.slice(11,16)],['Продолжительность',`${b.duration_minutes} мин.`],['Тариф',b.tariff_name],['Количество гостей',b.guest_count],['Стоимость в час',money(b.hourly_price)],['Итого',money(b.total_price)],['Контактное лицо',b.contact_name],['Почта',b.contact_email],['Телефон',b.contact_phone],['Комментарий',b.comment||'—']];
    $('detail-rows').replaceChildren(...rows.map(([k,v])=>{const d=el('div');d.append(el('dt',k),el('dd',v));return d;}));
    $('detail-history').replaceChildren(...(b.history||[]).map(h=>el('li',`${h.created_at} — ${statuses[h.new_status]||h.new_status}. ${h.comment||''}`)));
    $('detail-cancel').hidden=!b.can_cancel;$('detail-cancel').disabled=false;$('detail-cancel').onclick=()=>cancel(b.id,$('detail-cancel'),loadDetails);
    $('profile-error').hidden=true;$('profile-content').hidden=false;
}
async function init(){
    if(!currentUser()){location.replace(loginUrl(location.pathname.split('/').pop()+location.search));return;}
    if($('status-filter')){$('status-filter').onchange=()=>loadProfile().catch(showError);$('logout').onclick=async()=>{await API.logout();location.replace('login.html');};await loadProfile();}else await loadDetails();
}
init().catch(showError);window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
window.addEventListener('storage',e=>{if(e.key?.startsWith('roomsforyou.mock.'))init().catch(showError);});
