import {audit} from './mock-audit.js';
import { catalogState, readAvailabilityState, scheduleFor } from './mock-admin.js';
import { currentUser, requireUser, register, login, logout } from './mock-auth.js';
import { readBookings, insertBooking, activeOverlap, cancelOwnedBooking } from './mock-store.js';
const MOCK_URL = new URL('../mock/', import.meta.url);
async function getMockData(fileName) {
    const response = await fetch(new URL(fileName, MOCK_URL), { cache: 'no-store' });
    if (!response.ok) throw new Error(`Ошибка загрузки данных: ${response.status}`);
    const result = await response.json();
    if (result.success !== true || !result.data) throw new Error(result.message || 'Не удалось получить данные');
    return result.data;
}
function getMoscowNow() {
    const parts = new Intl.DateTimeFormat('ru-RU', {timeZone:'Europe/Moscow',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'}).formatToParts(new Date());
    const v = Object.fromEntries(parts.map(p => [p.type,p.value]));
    return {date:`${v.year}-${v.month}-${v.day}`,time:`${v.hour}:${v.minute}:${v.second}`};
}
export function getMoscowDate(offset = 0) {
    const date = new Date(getMoscowNow().date + 'T00:00:00Z');
    date.setUTCDate(date.getUTCDate() + offset);
    return date.toISOString().slice(0,10);
}
function toMinutes(time) { const [h,m] = time.split(':').map(Number); return h*60+m; }
function toTime(minutes) { return `${String(Math.floor(minutes/60)).padStart(2,'0')}:${String(minutes%60).padStart(2,'0')}`; }
function validDate(date) {
    if (typeof date !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(date)) return false;
    const d = new Date(date+'T00:00:00Z');
    return Number.isFinite(d.getTime()) && d.toISOString().slice(0,10) === date;
}
function validId(id) { return /^[1-9]\d*$/.test(String(id)) && Number.isSafeInteger(Number(id)); }
function validTime(value) { return typeof value === 'string' && /^\d{4}-\d{2}-\d{2} (?:[01]\d|2[0-3]):(?:00|30):00$/.test(value); }
export const API = {
    async register(input) { return register(input); },
    async login(input) { return login(input); },
    async logout() { logout(); },
    async getMe() { return requireUser(); },
    async getMyBookings(status='all') {
        const user=requireUser();
        if(!['all','pending','confirmed','cancelled','completed'].includes(status))throw new Error('Неизвестный статус.');
        const now=getMoscowNow(),stamp=`${now.date} ${now.time}`;
        const owned=readBookings().filter(b=>b.user_id===user.id).map(b=>({...b,can_cancel:['pending','confirmed'].includes(b.status)&&b.start_at>stamp})).sort((a,b)=>b.start_at.localeCompare(a.start_at));
        const bookings=owned.filter(b=>status==='all'||b.status===status);
        return {user_id:user.id,statistics:{total:owned.length,active:owned.filter(b=>b.can_cancel).length,cancelled:owned.filter(b=>b.status==='cancelled').length,completed:owned.filter(b=>b.status==='completed').length},total:bookings.length,bookings};
    },
    async cancelBooking(id) {
        const user=requireUser();
        if(!validId(id))throw new Error('Бронирование не найдено.');
        const write=()=>{if(currentUser()?.id!==user.id)throw new Error('Сессия изменена. Войдите снова.');const n=getMoscowNow();const b=cancelOwnedBooking(Number(id),user.id,`${n.date} ${n.time}`);audit(user,'booking_cancel','booking',b.id,'Отмена бронирования пользователем');return b;};
        return globalThis.navigator?.locks?navigator.locks.request('roomsforyou.mock.booking.write',write):write();
    },
    async getObjects() { const {objects,tariffs}=await catalogState();return objects.filter(o=>o.is_active).map(o=>{const t=tariffs.find(t=>t.is_active&&Number(t.object_id)===Number(o.id)&&t.name==='Стандартный');return {...o,tariff_id:t?.id??null,price_per_hour:t?.price_per_hour??null,min_duration:t?.min_duration??null};}); },
    async getObject(id) {
        const room = (await this.getObjects()).find(o => Number(o.id) === Number(id));
        if (!room) throw new Error('Помещение не найдено');
        return room;
    },
    async getCategories() { const [data,objects]=await Promise.all([getMockData('categories.json'),this.getObjects()]);return data.categories.map(c=>({...c,object_count:objects.filter(o=>Number(o.category_id)===Number(c.id)).length})); },
    async getTariffs(objectId = null) {
        const state=await catalogState();const tariffs=state.tariffs.filter(t=>t.is_active&&state.objects.some(o=>o.is_active&&Number(o.id)===Number(t.object_id))).map(t=>({...t,object_name:state.objects.find(o=>Number(o.id)===Number(t.object_id)).name,price_per_30_minutes:Math.round(t.price_per_hour*50)/100}));
        return objectId === null ? tariffs : tariffs.filter(t => Number(t.object_id) === Number(objectId));
    },
    async getAvailability(objectId,date) {
        if (!validDate(date)) throw new Error('Некорректная дата');
        const [data,object] = await Promise.all([getMockData('availability.json'),this.getObject(objectId)]);
        const now = getMoscowNow();
        const bookings = data.bookings.filter(b => Number(b.object_id) === Number(objectId) && getMoscowDate(b.day_offset) === date && ['confirmed','pending'].includes(b.status));
        const local = readBookings();
        const admin=readAvailabilityState(),weekday=new Date(date+'T00:00:00Z').getUTCDay()||7, schedule=scheduleFor(admin,objectId,weekday,data);
        const slots = [], duration = Number(data.slot_duration), workStart = toMinutes(schedule.start_time), workEnd = toMinutes(schedule.end_time);
        if(!schedule.is_working)return {object_id:Number(objectId),object_name:object.name,date,is_working:false,slot_duration:duration,total_slots:0,available_slots:0,unavailable_slots:0,slots:[]};
        if (!Number.isInteger(duration) || duration <= 0 || !Number.isFinite(workStart) || !Number.isFinite(workEnd)) throw new Error('Некорректное расписание');
        for (let start=workStart;start+duration<=workEnd;start+=duration) {
            const end=start+duration, startTime=toTime(start), endTime=toTime(end);
            const startAt=`${date} ${startTime}:00`, endAt=`${date} ${endTime}:00`;
            const isPast=startAt<=`${now.date} ${now.time}`;
            const isBooked=bookings.some(b=>start<toMinutes(b.end_time)&&end>toMinutes(b.start_time)) || activeOverlap(local,objectId,startAt,endAt);
            const blocked=admin.blocks.some(b=>Number(b.object_id)===Number(objectId)&&b.start_at<endAt&&b.end_at>startAt);
            const status=isPast?'past':blocked?'blocked':isBooked?'booked':'available';
            slots.push({start_time:startTime,end_time:endTime,start_at:startAt,end_at:endAt,status,is_available:status==='available'});
        }
        const availableSlots=slots.filter(s=>s.is_available).length;
        return {object_id:Number(objectId),object_name:object.name,date,is_working:true,work_start:schedule.start_time,work_end:schedule.end_time,slot_duration:duration,total_slots:slots.length,available_slots:availableSlots,unavailable_slots:slots.length-availableSlots,slots};
    },
    // Повторная проверка параметров, полученных из URL; цена всегда берётся из тарифа.
    async getBookingQuote(input) {
        const {object_id,tariff_id,start_at,end_at}=input;
        if (!validId(object_id)||!validId(tariff_id)||!validTime(start_at)||!validTime(end_at)) throw new Error('Выберите помещение, тариф и время в календаре.');
        const date=start_at.slice(0,10);
        if (!validDate(date)||end_at.slice(0,10)!==date||end_at<=start_at) throw new Error('Некорректный интервал бронирования.');
        const [room,tariffs,availability]=await Promise.all([this.getObject(object_id),this.getTariffs(object_id),this.getAvailability(object_id,date)]);
        const tariff=tariffs.find(t=>Number(t.id)===Number(tariff_id));
        const price=Number(tariff?.price_per_hour), min=Number(tariff?.min_duration);
        if (!tariff||!Number.isFinite(price)||price<=0||!Number.isInteger(min)||min<=0) throw new Error('Тариф недоступен.');
        const minutes=toMinutes(end_at.slice(11))-toMinutes(start_at.slice(11));
        if (minutes<min||minutes%30!==0) throw new Error(`Минимальная аренда — ${min} мин., шаг — 30 мин.`);
        const selected=availability.slots.filter(s=>s.start_at>=start_at&&s.end_at<=end_at);
        if (!availability.is_working||!selected.length||selected[0].start_at!==start_at||selected.at(-1).end_at!==end_at||selected.some((s,i)=>!s.is_available||s.status!=='available'||(i>0&&selected[i-1].end_at!==s.start_at))) throw new Error('Выбранное время недоступно. Вернитесь в календарь.');
        return {room,tariff,date,start_at,end_at,duration_minutes:minutes,hourly_price:price,total_price:Math.round(Math.round(price*100)*minutes/60)/100};
    },
    async createBooking(input) {
        const user=requireUser();
        const quote=await this.getBookingQuote(input);
        const name=String(input.contact_name??'').trim(),email=String(input.contact_email??'').trim().toLowerCase();
        const rawPhone=String(input.contact_phone??'').trim(),phone=rawPhone.replace(/[\s()-]/g,'');
        const guests=Number(input.guest_count),comment=String(input.comment??'').trim();
        if(name.length<2||name.length>150) throw new Error('Введите имя и фамилию (2–150 символов).');
        if(email.length>255||!/^\S+@[^\s@]+\.[^\s@]+$/.test(email)||email.split('@').length!==2) throw new Error('Введите корректную электронную почту.');
        if(!/^\+?\d{7,15}$/.test(phone)||rawPhone.length>30) throw new Error('Введите корректный номер телефона (7–15 цифр).');
        if(!Number.isInteger(guests)||guests<1||guests>Number(quote.room.capacity)) throw new Error('Количество гостей превышает вместимость или не указано.');
        if(comment.length>500) throw new Error('Комментарий не должен превышать 500 символов.');
        if(input.agreement!==true) throw new Error('Подтвердите согласие с правилами.');
        const now=getMoscowNow();
        if (quote.start_at<=`${now.date} ${now.time}`) throw new Error('Время бронирования уже прошло.');
        const record={user_id:user.id,object_id:Number(quote.room.id),object_name:quote.room.name,category:quote.room.category,image:quote.room.image,capacity:Number(quote.room.capacity),area:Number(quote.room.area),tariff_id:Number(quote.tariff.id),tariff_name:quote.tariff.name,start_at:quote.start_at,end_at:quote.end_at,duration_minutes:quote.duration_minutes,guest_count:guests,contact_name:name,contact_email:email,contact_phone:phone,hourly_price:quote.hourly_price,total_price:quote.total_price,status:'confirmed',comment,created_at:`${now.date} ${now.time}`};
        // В браузерах с Web Locks синхронизируем записи между вкладками одного origin.
        const write=async()=>{if(currentUser()?.id!==user.id)throw new Error('Сессия изменена. Войдите снова.');const q=await this.getBookingQuote(input);if(currentUser()?.id!==user.id)throw new Error('Сессия изменена. Войдите снова.');if(guests>Number(q.room.capacity))throw new Error('Вместимость помещения изменилась.');if(q.total_price!==record.total_price||q.hourly_price!==record.hourly_price)throw new Error('Стоимость изменилась. Проверьте тариф заново.');const n=getMoscowNow();if(record.start_at<=`${n.date} ${n.time}`)throw new Error('Время уже прошло.');const b=insertBooking({...record,object_name:q.room.name,category:q.room.category,image:q.room.image,capacity:Number(q.room.capacity),area:Number(q.room.area),tariff_name:q.tariff.name});audit(user,'booking_create','booking',b.id,'Создание бронирования');return b;};
        if (globalThis.navigator?.locks) return navigator.locks.request('roomsforyou.mock.booking.write',write);
        return write();
    },
    async getBooking(id) {
        if(!validId(id)) throw new Error('Бронирование не найдено.');
        const user=requireUser();
        const booking=readBookings().find(b=>Number(b.id)===Number(id)&&b.user_id===user.id);
        if(!booking) throw new Error('Бронирование не найдено в этом браузере.');
        const n=getMoscowNow();return {...booking,can_cancel:['pending','confirmed'].includes(booking.status)&&booking.start_at>`${n.date} ${n.time}`};
    }
};
