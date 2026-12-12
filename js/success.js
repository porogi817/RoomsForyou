import { currentUser, loginUrl } from './mock-auth.js';
import { API } from './api.js';
const $=id=>document.getElementById(id);
async function init(){
    try {
        if(!currentUser()){location.replace(loginUrl('success.html'+location.search));return;}
        const b=await API.getBooking(new URLSearchParams(location.search).get('id'));
        const values={number:b.booking_number,'room-name':b.object_name,'room-category':b.category,'room-info':`${b.capacity} чел. · ${b.area} м²`,status:({confirmed:'Подтверждено',pending:'Ожидает подтверждения',cancelled:'Отменено',completed:'Завершено'})[b.status]||'Неизвестно',date:b.start_at.slice(0,10).split('-').reverse().join('.'),start:b.start_at.slice(11,16),end:b.end_at.slice(11,16),duration:`${b.duration_minutes} мин.`,guests:`${b.guest_count} чел.`,contact:b.contact_name,email:b.contact_email,phone:b.contact_phone,total:`${Number(b.total_price).toLocaleString('ru-RU',{maximumFractionDigits:2})} ₽`};
        for(const [id,value] of Object.entries(values)) $(id).textContent=value;
        if(typeof b.image==='string'&&/^images\/[\w.-]+\.(jpg|jpeg|png|webp)$/i.test(b.image)){const img=$('room-image');img.alt=b.object_name;img.src=b.image;img.hidden=false;img.addEventListener('error',()=>{img.hidden=true;});}
        $('success-state').hidden=true; $('success-content').hidden=false;
    } catch(error) { $('state-title').textContent='Бронирование не найдено'; $('state-message').textContent=error.message||'Оформите новое бронирование.'; }
}
init();

window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
