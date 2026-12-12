// Изолированная имитация Web Locks для тестов без браузера.
// Node.js может предоставлять собственный navigator.locks; тесты не должны
// зависеть от реализации Web Locks конкретной версии Node.js.
const tails = new Map();
const locks = {
    request(name, callback) {
        if (typeof callback !== 'function') throw new TypeError('Expected lock callback');
        const previous = tails.get(name) ?? Promise.resolve();
        const result = previous.then(() => callback({name, mode: 'exclusive'}));
        // Освобождаем очередь и при успешном завершении, и при исключении.
        const tail = result.then(() => undefined, () => undefined);
        tails.set(name, tail);
        tail.then(() => { if (tails.get(name) === tail) tails.delete(name); });
        return result;
    }
};
Object.defineProperty(globalThis, 'navigator', {
    value: {locks}, configurable: true, writable: true
});
