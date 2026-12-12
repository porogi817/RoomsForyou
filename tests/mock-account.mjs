// Запуск: node tests/mock-account.mjs
import './test-browser.mjs';
import assert from 'node:assert/strict';
class Storage { #m=new Map();getItem(k){return this.#m.get(k)??null;}setItem(k,v){this.#m.set(k,String(v));}removeItem(k){this.#m.delete(k);}}
globalThis.localStorage=new Storage();globalThis.sessionStorage=new Storage();
const fixtures={objects:{objects:[{id:1,name:'Green Room',category:'Переговорная',category_id:1,capacity:8,area:24,image:'images/room1.jpg',price_per_hour:800,min_duration:30}]},tariffs:{tariffs:[{id:1,object_id:1,name:'Стандартный',price_per_hour:800,min_duration:30}]},availability:{work_start:'09:00',work_end:'21:00',slot_duration:30,bookings:[{object_id:1,day_offset:1,start_time:'10:00',end_time:'11:00',status:'confirmed'}]}};
globalThis.fetch=async url=>({ok:true,json:async()=>({success:true,data:fixtures[url.pathname.split('/').pop().replace('.json','')]})});
const {API,getMoscowDate}=await import('../js/api.js');const {safeNext}=await import('../js/mock-auth.js');
const a={full_name:'Тест Первый',email:'a@example.com',phone:'+79991234567',password:'DemoPass123!'},b={...a,full_name:'Тест Второй',email:'b@example.com'};
const check=(msg)=>console.log('PASS:',msg);
await assert.rejects(API.getMe(),/Войдите/);check('Гость не авторизован');
const u=await API.register(a);assert.equal(u.role,'user');assert.equal(u.password_hash,undefined);assert.ok(!localStorage.getItem('roomsforyou.mock.users.v1').includes(a.password));check('Регистрация и отсутствие открытого пароля');
await assert.rejects(API.register({...a,email:'A@example.com'}),/уже зарегистрирован/);check('Дубликат почты отклонён');
await assert.rejects(API.login({...a,password:'WrongPass123'}),/Неверная/);check('Неверный пароль отклонён');
await API.login(a);assert.equal((await API.getMe()).id,u.id);check('Вход и текущий пользователь');
const date=getMoscowDate(1),input={object_id:1,tariff_id:1,start_at:`${date} 11:00:00`,end_at:`${date} 12:00:00`,contact_name:a.full_name,contact_email:a.email,contact_phone:a.phone,guest_count:4,agreement:true};
const booked=await API.createBooking(input);assert.equal(booked.user_id,u.id);assert.equal(booked.total_price,800);assert.equal((await API.getMyBookings()).total,1);check('Создание заказа и отображение в кабинете');
await assert.rejects(API.createBooking(input),/недоступно|занято/);check('Запрет повторного бронирования');
await API.logout();await assert.rejects(API.getBooking(booked.id),/Войдите/);check('Выход и запрет доступа гостю');
await API.register(b);await API.login(b);assert.equal((await API.getMyBookings()).total,0);await assert.rejects(API.getBooking(booked.id),/не найдено/);await assert.rejects(API.cancelBooking(booked.id),/не найдено/);check('Чужой заказ скрыт, просмотр и отмена запрещены');
await API.logout();await API.login(a);assert.equal((await API.getBooking(booked.id)).can_cancel,true);const cancelled=await API.cancelBooking(booked.id);assert.equal(cancelled.status,'cancelled');assert.equal(cancelled.history.length,2);assert.equal((await API.getMyBookings('cancelled')).total,1);check('Отмена, фильтр и история статусов');
await assert.rejects(API.cancelBooking(booked.id),/нельзя отменить/);check('Повторная отмена запрещена');
const av=await API.getAvailability(1,date);assert.equal(av.slots.find(s=>s.start_time==='11:00').is_available,true);await API.createBooking(input);check('Отменённое время снова доступно');
assert.equal(safeNext('https://example.com'),'profile.html');assert.equal(safeNext('booking.html?id=1'),'booking.html?id=1');check('Локальное перенаправление');
console.log('ALL CHECKS PASSED');
