// Проверка фактических JSON-файлов проекта, без PHP, браузера и MySQL.
import './test-browser.mjs';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
class Storage {
    #data = new Map();
    getItem(key) { return this.#data.get(key) ?? null; }
    setItem(key, value) { this.#data.set(key, String(value)); }
    removeItem(key) { this.#data.delete(key); }
}
globalThis.localStorage = new Storage();
globalThis.sessionStorage = new Storage();
const fixtures = {};
for (const name of ['objects', 'categories', 'tariffs', 'availability']) {
    const source = new URL(`../mock/${name}.json`, import.meta.url);
    fixtures[name] = JSON.parse((await readFile(source, 'utf8')).replace(/^\uFEFF/, ''));
    assert.equal(fixtures[name].success, true, name);
    assert.ok(fixtures[name].data, name);
}
globalThis.fetch = async url => {
    const name = new URL(url).pathname.split('/').pop().replace(/\.json$/, '');
    return {ok: Object.hasOwn(fixtures, name), status: Object.hasOwn(fixtures, name) ? 200 : 404,
        json: async () => structuredClone(fixtures[name])};
};
const {API, getMoscowDate} = await import('../js/api.js');
const {Admin} = await import('../js/mock-admin.js');
const pass = message => console.log('PASS:', message);
const rooms = await API.getObjects(), cats = await API.getCategories(), tariffs = await API.getTariffs();
assert.equal(rooms.length, 6); assert.equal(cats.length, 6); assert.equal(tariffs.length, 6);
for (const room of rooms) {
    assert.ok(cats.some(c => c.id === room.category_id));
    assert.ok(tariffs.some(t => t.id === room.tariff_id && t.object_id === room.id && t.price_per_hour === room.price_per_hour));
}
pass('Фактические JSON: 6 помещений, 6 категорий, 6 тарифов и связи между ними');
const tomorrow = getMoscowDate(1), date = getMoscowDate(2);
const counts = await Promise.all(rooms.map(r => API.getAvailability(r.id, tomorrow)));
assert.equal(counts.filter(v => v.available_slots > 0).length, 5);
assert.equal(counts.find(v => v.object_id === 1).available_slots, 22);
assert.equal(counts.find(v => v.object_id === 2).available_slots, 0);
assert.equal(counts.find(v => v.object_id === 3).available_slots, 20);
assert.equal((await API.getAvailability(1,date)).available_slots,24);
pass('Доступность на завтра и послезавтра соответствует демонстрационным данным');
const user={full_name:'Тест Приёмка',email:'acceptance@example.com',phone:'+79991234567',password:'DemoPass123!'};
await API.register(user); await API.login(user);
const input=(start,end)=>({object_id:1,tariff_id:1,start_at:`${date} ${start}:00`,end_at:`${date} ${end}:00`,guest_count:4,contact_name:user.full_name,contact_email:user.email,contact_phone:user.phone,agreement:true});
const first=await API.createBooking(input('10:00','11:00'));
assert.equal(first.total_price,800); assert.equal(first.status,'confirmed');
pass('Приёмка: бронирование 10:00–11:00, стоимость 800 ₽');
await assert.rejects(API.createBooking(input('10:30','11:30')), /недоступно|занято/);
pass('Приёмка: пересечение 10:30–11:30 отклонено');
const second=await API.createBooking(input('11:00','12:00'));
assert.equal(second.status,'confirmed');
pass('Приёмка: соседний интервал 11:00–12:00 разрешён');
await API.cancelBooking(first.id);
let av=await API.getAvailability(1,date);
assert.equal(av.slots.find(s=>s.start_time==='10:00').status,'available');
assert.equal(av.slots.find(s=>s.start_time==='10:30').status,'available');
assert.equal(av.slots.find(s=>s.start_time==='11:00').status,'booked');
await API.createBooking(input('10:00','11:00'));
pass('Приёмка: отмена освобождает исходный интервал, соседняя бронь сохраняется');
await assert.rejects(API.createBooking({...input('13:00','14:00'),guest_count:9}),/вместимость/);
await assert.rejects(API.createBooking({...input('13:00','14:00'),agreement:false}),/согласие/);
pass('Проверка вместимости и обязательного согласия');
await API.logout(); await API.login({email:'admin@example.com',password:'AdminTest123!'});
const weekday=new Date(date+'T00:00:00Z').getUTCDay()||7;
await Admin.saveSchedule({object_id:1,day_of_week:weekday,start_time:'09:00',end_time:'18:00',is_working:true});
const block=await Admin.addBlock({object_id:1,start_at:`${date} 15:00:00`,end_at:`${date} 16:00:00`,reason:'Учебный тест'});
av=await API.getAvailability(1,date);
assert.equal(av.work_end,'18:00'); assert.equal(av.total_slots,18); assert.equal(av.slots.find(s=>s.start_time==='15:00').status,'blocked');
await Admin.deleteBlock(block.id);
assert.equal((await API.getAvailability(1,date)).slots.find(s=>s.start_time==='15:00').status,'available');
pass('Изменение графика и блокировки отражаются в доступности');
console.log('ALL CHECKS PASSED');
