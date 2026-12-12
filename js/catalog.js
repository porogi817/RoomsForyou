
import { API, getMoscowDate } from "./api.js";

const roomsGrid = document.querySelector(".rooms-grid");
const filtersForm = document.querySelector(".filters");

const roomType = document.getElementById("room-type");
const bookingDate = document.getElementById("booking-date");
const availability = document.getElementById("availability");

const searchButton = filtersForm.querySelector("button");

let allRooms = [];

function createRoomCard(room, date) {

    const card = document.createElement("article");

    card.className = "room-card";

    card.innerHTML = `
        <img alt="" loading="lazy">

        <div class="room-content">

            <span class="room-category"></span>

            <h3></h3>

            <p></p>

            <div class="room-info">
                <span class="room-capacity"></span>
                <span class="room-area"></span>
            </div>

            <p class="room-availability"></p>

            <div class="room-price"></div>

            <a class="btn btn-primary">
                Подробнее
            </a>

        </div>
    `;

    const image = card.querySelector("img");

    if (/^images\/[\w.-]+\.(jpg|jpeg|png|webp)$/i.test(room.image)) {
        image.src = room.image;
    }

    image.alt = room.name;

    card.querySelector(".room-category").textContent =
        room.category;

    card.querySelector("h3").textContent =
        room.name;

    card.querySelector("p").textContent =
        room.description;

    card.querySelector(".room-capacity").textContent =
        `${room.capacity} чел.`;

    card.querySelector(".room-area").textContent =
        `${room.area} м²`;

    const status = card.querySelector(".room-availability");

    if (room.available_slots > 0) {

        status.textContent =
            `Свободных интервалов: ${room.available_slots}`;

        status.classList.add("is-available");

    } else {

        status.textContent =
            "Нет свободных интервалов";

        status.classList.add("is-unavailable");
    }

    const price = card.querySelector(".room-price");

    if (room.price_per_hour !== null) {

        price.textContent =
            `${Number(room.price_per_hour).toLocaleString("ru-RU")} ₽ `;

        const unit = document.createElement("span");

        unit.textContent = "/ час";

        price.appendChild(unit);

    } else {

        price.textContent = "Тариф не установлен";
    }

    const params = new URLSearchParams({
        id: room.id,
        date: date
    });

    card.querySelector("a").href =
        `object.html?${params}`;

    return card;
}

function showMessage(message) {

    const paragraph = document.createElement("p");

    paragraph.textContent = message;
    paragraph.style.gridColumn = "1 / -1";

    roomsGrid.replaceChildren(paragraph);
}

function renderRooms(rooms, date) {

    roomsGrid.replaceChildren();

    if (rooms.length === 0) {

        showMessage(
            "Помещения по выбранным параметрам не найдены."
        );

        return;
    }

    const fragment = document.createDocumentFragment();

    rooms.forEach(room => {

        fragment.appendChild(
            createRoomCard(room, date)
        );

    });

    roomsGrid.appendChild(fragment);
}

async function loadCategories() {

    const categories = await API.getCategories();

    roomType.replaceChildren(
        new Option("Все помещения", "all")
    );

    categories.forEach(category => {

        roomType.appendChild(
            new Option(category.name, category.id)
        );

    });
}

async function applyFilters() {

    if (!filtersForm.reportValidity()) {
        return;
    }

    const selectedCategory = roomType.value;
    const selectedDate = bookingDate.value;
    const selectedAvailability = availability.value;

    searchButton.disabled = true;

    showMessage("Поиск помещений...");

    try {

        let rooms = allRooms.filter(room =>

            selectedCategory === "all" ||

            Number(room.category_id) === Number(selectedCategory)
        );

        rooms = await Promise.all(

            rooms.map(async room => {

                const result = await API.getAvailability(
                    room.id,
                    selectedDate
                );

                return {
                    ...room,
                    available_slots: result.available_slots
                };
            })
        );

        if (selectedAvailability === "available") {

            rooms = rooms.filter(
                room => room.available_slots > 0
            );

        } else if (selectedAvailability === "unavailable") {

            rooms = rooms.filter(
                room => room.available_slots === 0
            );
        }

        renderRooms(rooms, selectedDate);

    } catch (error) {

        console.error("Ошибка фильтрации:", error);

        showMessage(
            "Не удалось получить данные о помещениях."
        );

    } finally {

        searchButton.disabled = false;
    }
}

async function initCatalog() {

    searchButton.disabled = true;

    showMessage("Загрузка помещений...");

    bookingDate.min = getMoscowDate();

    bookingDate.value = getMoscowDate(1);

    try {

        allRooms = await API.getObjects();

        await loadCategories();

        await applyFilters();

        filtersForm.addEventListener("submit", event => {

            event.preventDefault();

            applyFilters();
        });

    } catch (error) {

        console.error("Ошибка каталога:", error);

        showMessage(
            "Не удалось загрузить каталог. Обновите страницу."
        );
    }
}

if (roomsGrid) {

    initCatalog();
}
