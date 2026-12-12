import { API, getMoscowDate } from "./api.js";

const $ = id => document.getElementById(id);
const params = new URLSearchParams(location.search);
const money = new Intl.NumberFormat("ru-RU", {
    maximumFractionDigits: 2
});

function selectedDate() {
    const date = params.get("date");
    const today = getMoscowDate();
    if (date && /^\d{4}-\d{2}-\d{2}$/.test(date)) {
        const parsed = new Date(`${date}T00:00:00Z`);
        if (!Number.isNaN(parsed.getTime()) &&
            parsed.toISOString().slice(0, 10) === date && date >= today) {
            return date;
        }
    }
    return getMoscowDate(1);
}

function renderList(id, value, separator) {
    const list = $(id);
    const entries = (Array.isArray(value) ? value : String(value ?? "").split(separator))
        .map(item => String(item).trim()).filter(Boolean);
    list.replaceChildren();
    for (const entry of entries.length ? entries : ["Информация не указана"]) {
        const li = document.createElement("li");
        li.textContent = entry;
        list.append(li);
    }
}

function showError(title, message) {
    $("object-layout").hidden = true;
    $("object-state-title").textContent = title;
    $("object-state-message").textContent = message;
    $("object-state").hidden = false;
    document.title = `${title} — RoomsForyou`;
}

function renderObject(room, tariffs, availability, date) {
    document.title = `${room.name} — RoomsForyou`;
    $("object-breadcrumb").textContent = room.name;
    $("object-name").textContent = room.name;
    $("object-category").textContent = room.category;
    $("object-capacity").textContent = `До ${room.capacity} чел.`;
    $("object-area").textContent = `${room.area} м²`;
    $("object-hours").textContent = availability.is_working
        ? `${availability.work_start.slice(0, 5)} – ${availability.work_end.slice(0, 5)}`
        : "Нерабочий день";
    $("object-description").textContent = room.description || "Описание не указано.";

    const image = $("object-image");
    if (typeof room.image === "string" && /^images\/[\w.-]+\.(jpg|jpeg|png|webp)$/i.test(room.image)) {
        image.alt = room.name;
        image.addEventListener("error", () => { $("object-image-box").hidden = true; }, { once: true });
        image.src = room.image;
    } else {
        $("object-image-box").hidden = true;
    }

    renderList("object-equipment", room.equipment, /[,;\n]+/);
    renderList("object-rules", room.rules, /\n+|;\s*|(?<=\.)\s+/);

    const standard = tariffs.find(t => Number(t.id) === Number(room.tariff_id))
        || tariffs.find(t => t.name === "Стандартный") || tariffs[0];
    const price = $("object-price");
    const link = $("object-calendar-link");
    if (standard && Number.isFinite(Number(standard.price_per_hour)) && Number(standard.price_per_hour) > 0) {
        price.textContent = `${money.format(Number(standard.price_per_hour))} ₽ `;
        const unit = document.createElement("span");
        unit.textContent = "/ час";
        price.append(unit);
        $("object-tariff").textContent = `${standard.name}. Минимальная аренда — ${standard.min_duration} мин.`;
        link.href = `calendar.html?${new URLSearchParams({ id: String(room.id), date, tariff_id: String(standard.id) })}`;
        link.hidden = false;
    } else {
        price.textContent = "Тариф не установлен";
        $("object-tariff").textContent = "Бронирование пока недоступно.";
        link.hidden = true;
    }

    const dateLabel = date.split("-").reverse().join(".");
    $("object-availability").textContent = `${dateLabel}: ${availability.available_slots > 0
        ? `свободных интервалов — ${availability.available_slots}`
        : "нет свободных интервалов"}.`;
    $("object-state").hidden = true;
    $("object-layout").hidden = false;
}

async function initObject() {
    const id = params.get("id");
    if (!id || !/^[1-9]\d*$/.test(id) || !Number.isSafeInteger(Number(id))) {
        showError("Помещение не найдено", "Выберите помещение в каталоге.");
        return;
    }
    try {
        const rooms = await API.getObjects();
        const room = rooms.find(item => Number(item.id) === Number(id));
        if (!room) {
            showError("Помещение не найдено", "Такого помещения нет в каталоге.");
            return;
        }
        const date = selectedDate();
        const [tariffs, availability] = await Promise.all([
            API.getTariffs(room.id),
            API.getAvailability(room.id, date)
        ]);
        renderObject(room, tariffs, availability, date);
    } catch (error) {
        console.error("Ошибка загрузки помещения:", error);
        showError("Не удалось загрузить помещение", "Проверьте тестовые JSON-файлы и обновите страницу.");
    }
}

initObject();
