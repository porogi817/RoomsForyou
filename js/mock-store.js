// Только демонстрационные данные. Не использовать реальные персональные данные.
export const BOOKING_KEY = 'roomsforyou.mock.bookings.v1';
export function readBookings() {
    const raw = localStorage.getItem(BOOKING_KEY);
    if (raw === null) return [];
    const data = JSON.parse(raw);
    if (!Array.isArray(data)) throw new Error('Некорректное локальное хранилище бронирований.');
    return data;
}
export function activeOverlap(bookings, objectId, start, end) {
    return bookings.some(b => Number(b.object_id) === Number(objectId) &&
        ['pending', 'confirmed'].includes(b.status) && b.start_at < end && b.end_at > start);
}
export function insertBooking(record) {
    const bookings = readBookings();
    if (activeOverlap(bookings, record.object_id, record.start_at, record.end_at)) {
        throw new Error('Выбранное время уже занято. Вернитесь в календарь.');
    }
    let id, number;
    do {
        const bytes = crypto.getRandomValues(new Uint8Array(6));
        const hex = Array.from(bytes, x => x.toString(16).padStart(2, '0')).join('');
        id = parseInt(hex, 16); number = `RF-${hex.toUpperCase()}`;
    } while (!id || bookings.some(b => b.id === id || b.booking_number === number));
    const booking = { ...record, id, booking_number: number, history:[{old_status:null,new_status:record.status,created_at:record.created_at,comment:"Создание бронирования"}] };
    localStorage.setItem(BOOKING_KEY, JSON.stringify([...bookings, booking]));
    return booking;
}

export function cancelOwnedBooking(id,userId,now){
    const bookings=readBookings(),i=bookings.findIndex(b=>b.id===id&&b.user_id===userId);
    if(i<0)throw new Error('Бронирование не найдено.');
    const b=bookings[i];
    if(!['pending','confirmed'].includes(b.status)||b.start_at<=now)throw new Error('Это бронирование нельзя отменить.');
    const next={...b,status:'cancelled',history:[...(b.history||[]),{old_status:b.status,new_status:'cancelled',created_at:now,comment:'Отмена пользователем'}]};
    bookings[i]=next;localStorage.setItem(BOOKING_KEY,JSON.stringify(bookings));return {...next,can_cancel:false};
}
