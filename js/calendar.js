import { API, getMoscowDate } from './api.js';

const $ = id => document.getElementById(id);
const params = new URLSearchParams(location.search);
const money = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 });
const monthFormat = new Intl.DateTimeFormat('ru-RU', { month: 'long', year: 'numeric', timeZone: 'UTC' });
const dateFormat = new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
const toDate = value => new Date(`${value}T00:00:00Z`);
const iso = value => value.toISOString().slice(0, 10);
const toMinutes = value => Number(value.slice(0, 2)) * 60 + Number(value.slice(3, 5));
const validId = value => /^[1-9]\d*$/.test(value ?? '') && Number.isSafeInteger(Number(value));
function validDate(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value ?? '')) return false;
    const parsed = toDate(value);
    return Number.isFinite(parsed.getTime()) && iso(parsed) === value;
}
function monthOf(date) {
    const d = toDate(date);
    d.setUTCDate(1);
    return d;
}
function monthShift(month, offset) {
    const next = new Date(month);
    next.setUTCMonth(next.getUTCMonth() + offset);
    return next;
}
let date = validDate(params.get('date')) && params.get('date') >= getMoscowDate()
    ? params.get('date') : getMoscowDate(1);
let month = monthOf(date);
let room, tariff;
let slots = [], anchor = null, range = null, loading = false, requestVersion = 0;

function displayDate(value) { return value.split('-').reverse().join('.'); }
function setMessage(message, error = false) {
    $('selection-message').textContent = message;
    $('selection-message').classList.toggle('is-error', error);
}
function durationText(minutes) {
    const hours = Math.floor(minutes / 60), remainder = minutes % 60;
    return [hours ? `${hours} ч` : '', remainder ? `${remainder} мин` : ''].filter(Boolean).join(' ') || '0 мин';
}
function selectedDetails() {
    if (!range) return null;
    const first = slots[range[0]], last = slots[range[1]];
    const minutes = toMinutes(last.end_time) - toMinutes(first.start_time);
    // Расчёт в копейках, с округлением до двух знаков.
    const total = Math.round(Math.round(Number(tariff.price_per_hour) * 100) * minutes / 60) / 100;
    return { first, last, minutes, total };
}
function updateSummary() {
    const selected = selectedDetails();
    $('summary-date').textContent = displayDate(date);
    $('summary-start').textContent = selected?.first.start_time ?? '—';
    $('summary-end').textContent = selected?.last.end_time ?? '—';
    $('summary-duration').textContent = selected ? durationText(selected.minutes) : '—';
    $('summary-total').textContent = `${money.format(selected?.total ?? 0)} ₽`;
    $('clear-selection').disabled = loading || !selected;
    $('continue-booking').disabled = loading || !selected || selected.minutes < Number(tariff.min_duration);
    const link = `object.html?${new URLSearchParams({ id: String(room.id), date })}`;
    $('calendar-back').href = link;
    $('calendar-object-link').href = link;
}
function renderDays() {
    const grid = $('calendar-days');
    grid.replaceChildren();
    const title = monthFormat.format(month);
    $('calendar-month-title').textContent = title.charAt(0).toUpperCase() + title.slice(1);
    const today = getMoscowDate();
    $('month-prev').disabled = iso(month) <= iso(monthOf(today));
    $('month-next').disabled = month.getUTCFullYear() >= 9999 && month.getUTCMonth() === 11;
    const blanks = (month.getUTCDay() + 6) % 7;
    const next = monthShift(month, 1);
    next.setUTCDate(0);
    for (let i = 0; i < blanks; i++) {
        const blank = document.createElement('span');
        blank.className = 'calendar-day empty'; blank.setAttribute('aria-hidden', 'true'); grid.append(blank);
    }
    for (let day = 1; day <= next.getUTCDate(); day++) {
        const value = new Date(month); value.setUTCDate(day);
        const key = iso(value);
        const button = document.createElement('button');
        button.type = 'button'; button.className = 'calendar-day'; button.textContent = day;
        button.disabled = key < today;
        button.classList.toggle('selected-day', key === date);
        button.setAttribute('aria-pressed', String(key === date));
        button.setAttribute('aria-label', dateFormat.format(value));
        if (key === today) button.setAttribute('aria-current', 'date');
        button.addEventListener('click', () => { if (key !== date || slots.length === 0) loadDate(key); });
        grid.append(button);
    }
}
function drawSlots() {
    const grid = $('time-grid'); grid.replaceChildren();
    const classes = { available: 'available', booked: 'occupied', blocked: 'blocked', past: 'past' };
    const labels = { available: 'Свободно', booked: 'Занято', blocked: 'Заблокировано', past: 'Прошло' };
    slots.forEach((slot, index) => {
        const button = document.createElement('button');
        const available = slot.is_available === true && slot.status === 'available';
        const selected = available && range !== null && index >= range[0] && index <= range[1];
        button.type = 'button';
        button.className = `time-slot ${selected ? 'selected' : (available ? 'available' : (slot.status === 'available' ? 'occupied' : classes[slot.status] || 'occupied'))}`;
        button.textContent = `${slot.start_time}–${slot.end_time}`;
        button.disabled = !available;
        button.setAttribute('aria-pressed', String(selected));
        button.setAttribute('aria-label', `${button.textContent}, ${selected ? 'Выбрано' : (available ? 'Свободно' : slot.status === 'available' ? 'Недоступно' : labels[slot.status] || 'Недоступно')}`);
        button.addEventListener('click', () => chooseSlot(index));
        grid.append(button);
    });
}
function chooseSlot(index) {
    if (loading || !slots[index]?.is_available || slots[index].status !== 'available') return;
    if (anchor === index) { clearSelection(); return; }
    const start = anchor === null ? index : Math.min(anchor, index);
    const end = anchor === null ? index : Math.max(anchor, index);
    for (let i = start; i <= end; i++) {
        if (!slots[i].is_available || slots[i].status !== 'available' || (i > start && slots[i - 1].end_at !== slots[i].start_at)) {
            setMessage('Нельзя выбрать время через занятый или недоступный интервал. Сбросьте выбор или выберите соседнее свободное время.', true);
            return;
        }
    }
    if (anchor === null) anchor = index;
    range = [start, end];
    const selected = selectedDetails();
    const min = Number(tariff.min_duration);
    setMessage(selected.minutes < min ? `Минимальная аренда — ${min} мин. Расширьте выбранный интервал.` : 'Время выбрано. Можно продолжить бронирование.', selected.minutes < min);
    drawSlots(); updateSummary();
    // После перерисовки сохраняем клавиатурный фокус на выбранном интервале.
    $('time-grid').children[index]?.focus({ preventScroll: true });
}
function clearSelection() {
    anchor = null; range = null;
    drawSlots(); updateSummary();
    setMessage('Выберите свободный интервал. Для увеличения времени нажмите другой свободный интервал.');
}
async function loadDate(value) {
    const version = ++requestVersion;
    date = value; month = monthOf(value); slots = []; range = null; anchor = null; loading = true;
    renderDays(); drawSlots(); updateSummary(); setMessage('');
    $('calendar-description').textContent = `${displayDate(date)} · Загрузка доступности…`;
    $('time-grid').setAttribute('aria-busy', 'true');
    try {
        const data = await API.getAvailability(room.id, value);
        if (version !== requestVersion) return;
        if (!Array.isArray(data.slots)) throw new Error('Некорректный список интервалов');
        slots = data.is_working ? data.slots : [];
        $('calendar-description').textContent = data.is_working
            ? `${dateFormat.format(toDate(date))} · ${data.work_start.slice(0,5)} – ${data.work_end.slice(0,5)}`
            : `${dateFormat.format(toDate(date))} · Нерабочий день`;
        $('calendar-hint').textContent = `Каждый интервал длится ${data.slot_duration} мин. Минимальная аренда — ${tariff.min_duration} мин. Первый щелчок задаёт начало выбора, второй — его границу.`;
        drawSlots();
        setMessage(slots.some(s => s.is_available && s.status === 'available')
            ? 'Выберите свободный интервал.' : 'На эту дату нет свободного времени. Выберите другой день.');
    } catch (error) {
        if (version !== requestVersion) return;
        console.error('Ошибка доступности:', error);
        $('calendar-description').textContent = 'Не удалось загрузить доступность.';
        setMessage('Нажмите на дату ещё раз, чтобы повторить загрузку.', true);
    } finally {
        if (version === requestVersion) {
            loading = false; $('time-grid').removeAttribute('aria-busy'); updateSummary();
        }
    }
}
async function init() {
    try {
        const id = params.get('id');
        if (!validId(id)) throw new Error('Выберите помещение в каталоге.');
        room = await API.getObject(id);
        const tariffs = await API.getTariffs(id);
        const tariffId = params.get('tariff_id');
        tariff = tariffId === null ? (tariffs.find(t => Number(t.id) === Number(room.tariff_id)) || tariffs[0])
            : tariffs.find(t => validId(tariffId) && Number(t.id) === Number(tariffId));
        if (!tariff || !Number.isFinite(Number(tariff.price_per_hour)) || Number(tariff.price_per_hour) <= 0 || !Number.isInteger(Number(tariff.min_duration)) || Number(tariff.min_duration) <= 0) {
            throw new Error('Для помещения не найден подходящий тариф.');
        }
        $('calendar-heading-room').textContent = `${room.name} · ${room.category}`;
        $('calendar-object-link').textContent = room.name;
        $('summary-name').textContent = room.name;
        $('summary-category').textContent = `${room.category} · ${room.capacity} чел.`;
        $('summary-tariff').textContent = `${money.format(Number(tariff.price_per_hour))} ₽ / час`;
        if (typeof room.image === 'string' && /^images\/[\w.-]+\.(jpg|jpeg|png|webp)$/i.test(room.image)) {
            const img = $('summary-image'); img.alt = room.name; img.addEventListener('error', () => { img.hidden = true; }); img.src = room.image; img.hidden = false;
        }
        $('month-prev').addEventListener('click', () => { month = monthShift(month, -1); renderDays(); });
        $('month-next').addEventListener('click', () => { month = monthShift(month, 1); renderDays(); });
        $('clear-selection').addEventListener('click', clearSelection);
        $('continue-booking').addEventListener('click', () => {
            const selected = selectedDetails();
            if (loading || !selected || selected.minutes < Number(tariff.min_duration)) return;
            const query = new URLSearchParams({ id: String(room.id), tariff_id: String(tariff.id), date, start_at: selected.first.start_at, end_at: selected.last.end_at });
            location.href = `booking.html?${query}`;
        });
        $('calendar-state').hidden = true; $('calendar-layout').hidden = false;
        await loadDate(date);
    } catch (error) {
        console.error('Ошибка календаря:', error);
        $('calendar-layout').hidden = true; $('calendar-state').hidden = false;
        $('calendar-state-title').textContent = 'Не удалось открыть календарь';
        $('calendar-state-message').textContent = error.message || 'Проверьте тестовые данные и повторите попытку.';
    }
}
init();
