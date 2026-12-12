import { currentUser, loginUrl } from './mock-auth.js';
import { API } from './api.js';
const $ = id => document.getElementById(id);
const params = new URLSearchParams(location.search);
const input = {object_id:params.get('id'),tariff_id:params.get('tariff_id'),start_at:params.get('start_at'),end_at:params.get('end_at')};
const money = v => `${Number(v).toLocaleString('ru-RU',{maximumFractionDigits:2})} ₽`;
const dateText = v => v.slice(0,10).split('-').reverse().join('.');
let submitting = false;
const back = `calendar.html?${new URLSearchParams({id:input.object_id??'',tariff_id:input.tariff_id??'',date:params.get('date')??''})}`;
$('state-back').href = input.object_id ? back : 'index.html#catalog';
$('calendar-back').href = back;
function errorMessage(message) { $('checkout-error').textContent=message; $('checkout-error').hidden=false; }
$('checkout-form').addEventListener('submit',async event=>{
    event.preventDefault();
    if(submitting || !$('checkout-form').reportValidity()) return;
    submitting=true; $('confirm').disabled=true; $('confirm').textContent='Сохранение…'; $('checkout-error').hidden=true;
    try {
        const booking=await API.createBooking({...input,contact_name:$('fullname').value,contact_email:$('email').value,contact_phone:$('phone').value,guest_count:Number($('guests').value),comment:$('comment').value,agreement:$('agreement').checked});
        location.href=`success.html?${new URLSearchParams({id:String(booking.id)})}`;
    } catch(error) {
        errorMessage(error.message||'Не удалось сохранить бронирование.');
        submitting=false; $('confirm').disabled=false; $('confirm').textContent='Подтвердить бронирование';
    }
});
async function init(){
    try {
        const user=currentUser();
        if(!user){location.replace(loginUrl('booking.html'+location.search));return;}
        $('fullname').value=user.full_name; $('email').value=user.email; $('phone').value=user.phone;
        if(params.get('date')!==input.start_at?.slice(0,10)) throw new Error('Дата не совпадает с выбранным интервалом.');
        const q=await API.getBookingQuote(input), r=q.room;
        $('room-link').textContent=r.name;
        const roomLink=`object.html?${new URLSearchParams({id:String(r.id),date:q.date})}`;
        $('room-link').href=roomLink; $('rules-link').href=roomLink+'#rules';
        $('room-name').textContent=r.name; $('room-info').textContent=`${r.category} · ${r.capacity} чел. · ${r.area} м²`;
        if(typeof r.image==='string'&&/^images\/[\w.-]+\.(jpg|jpeg|png|webp)$/i.test(r.image)) {const img=$('room-image');img.alt=r.name;img.src=r.image;img.hidden=false;img.addEventListener('error',()=>{img.hidden=true;});}
        $('date').textContent=dateText(q.date); $('start').textContent=q.start_at.slice(11,16); $('end').textContent=q.end_at.slice(11,16);
        $('duration').textContent=`${q.duration_minutes} мин.`; $('tariff').textContent=money(q.hourly_price)+' / час'; $('total').textContent=money(q.total_price);
        const capacity=Number(r.capacity);
        if(!Number.isSafeInteger(capacity)||capacity<1||capacity>10000) throw new Error('Некорректная вместимость помещения.');
        for(let i=1;i<=capacity;i++) $('guests').append(new Option(`${i} чел.`,String(i)));
        $('capacity-hint').textContent=`Максимальная вместимость помещения — ${capacity} чел.`;
        $('checkout-state').hidden=true; $('checkout-form').hidden=false; $('confirm').disabled=false;
    } catch(error) {
        $('state-title').textContent='Не удалось оформить бронирование'; $('state-message').textContent=error.message||'Повторите выбор времени.';
    }
}
init();
// При возврате со страницы подтверждения браузер может восстановить старую форму из кеша.
window.addEventListener('pageshow',event=>{if(event.persisted) location.reload();});
