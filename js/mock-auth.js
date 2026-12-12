import {audit} from './mock-audit.js';
// Учебная имитация авторизации. Не использовать реальные пароли и контакты.
const USERS='roomsforyou.mock.users.v1', SESSION='roomsforyou.mock.session.v1';
const hex=b=>Array.from(b,x=>x.toString(16).padStart(2,'0')).join('');
export const readUsers=()=>JSON.parse(localStorage.getItem(USERS)||'[]');
const publicUser=({password_hash,salt,...u})=>u;
async function hash(password,salt){
    const enc=new TextEncoder();
    const key=await crypto.subtle.importKey('raw',enc.encode(password),'PBKDF2',false,['deriveBits']);
    return hex(new Uint8Array(await crypto.subtle.deriveBits({name:'PBKDF2',salt:enc.encode(salt),iterations:150000,hash:'SHA-256'},key,256)));
}
export const DEMO_ADMIN_EMAIL='admin@example.com';
const emailValue=v=>String(v??'').trim().toLowerCase();
export function currentUser(){
    const id=sessionStorage.getItem(SESSION);
    const u=readUsers().find(u=>String(u.id)===id&&u.is_active===true);
    return u?publicUser(u):null;
}
export function requireUser(){const u=currentUser();if(!u)throw new Error('Войдите в аккаунт.');return u;}
export async function register(input){
    const full_name=String(input.full_name??'').trim(),email=emailValue(input.email),phone=String(input.phone??'').replace(/[\s()-]/g,''),password=String(input.password??'');
    if(full_name.length<2||full_name.length>150)throw new Error('Введите имя (2–150 символов).');
    if(email===DEMO_ADMIN_EMAIL)throw new Error('Этот адрес зарезервирован для демонстрационного администратора.');
    if(email.length>255||!/^\S+@[^\s@]+\.[^\s@]+$/.test(email)||email.split('@').length!==2)throw new Error('Введите корректную почту.');
    if(!/^\+?\d{7,15}$/.test(phone))throw new Error('Введите телефон (7–15 цифр).');
    if(password.length<8||new TextEncoder().encode(password).length>72||password.includes('\0'))throw new Error('Пароль: от 8 символов до 72 байт.');
    const salt=hex(crypto.getRandomValues(new Uint8Array(16))),password_hash=await hash(password,salt);
    const write=()=>{const users=readUsers();if(users.some(u=>u.email===email))throw new Error('Пользователь с такой почтой уже зарегистрирован.');
        let id;do{id=parseInt(hex(crypto.getRandomValues(new Uint8Array(6))),16);}while(!id||users.some(u=>u.id===id));
        const u={id,full_name,email,phone,role:'user',is_active:true,created_at:new Date().toISOString(),salt,password_hash};localStorage.setItem(USERS,JSON.stringify([...users,u]));audit(u,'register','user',u.id,'Регистрация пользователя');return publicUser(u);};
    return globalThis.navigator?.locks?navigator.locks.request('roomsforyou.mock.users.write',write):write();
}
export async function login(input){
    if(emailValue(input.email)===DEMO_ADMIN_EMAIL&&String(input.password??'')==='AdminTest123!')await ensureDemoAdmin();
    const u=readUsers().find(u=>u.email===emailValue(input.email));
    if(!u||await hash(String(input.password??''),u.salt)!==u.password_hash)throw new Error('Неверная почта или пароль.');
    if(!u.is_active)throw new Error('Аккаунт заблокирован.');
    sessionStorage.setItem(SESSION,String(u.id));audit(u,'login','user',u.id,'Вход в аккаунт');return publicUser(u);
}
async function ensureDemoAdmin(){
    if(readUsers().some(u=>u.email===DEMO_ADMIN_EMAIL))return;
    const salt=hex(crypto.getRandomValues(new Uint8Array(16))),password_hash=await hash('AdminTest123!',salt);
    const write=()=>{const users=readUsers();if(users.some(u=>u.email===DEMO_ADMIN_EMAIL))return;let id;do{id=parseInt(hex(crypto.getRandomValues(new Uint8Array(6))),16);}while(!id||users.some(u=>u.id===id));localStorage.setItem(USERS,JSON.stringify([...users,{id,full_name:'Тестовый администратор',email:DEMO_ADMIN_EMAIL,phone:'+79990000000',role:'admin',is_active:true,created_at:new Date().toISOString(),salt,password_hash}]));};
    return globalThis.navigator?.locks?navigator.locks.request('roomsforyou.mock.users.write',write):write();
}
export function logout(){const u=currentUser();sessionStorage.removeItem(SESSION);if(u)audit(u,'logout','user',u.id,'Выход из аккаунта');}
export function listPublicUsers(){const actor=requireUser();if(actor.role!=='admin')throw new Error('Доступ разрешён только администратору.');return readUsers().map(publicUser);}
export async function setUserActive(id,enabled){const actor=requireUser();if(actor.role!=='admin')throw new Error('Доступ разрешён только администратору.');if(typeof enabled!=='boolean')throw new Error('Некорректный статус.');const write=()=>{if(currentUser()?.id!==actor.id||currentUser()?.role!=='admin')throw new Error('Сессия изменена.');const users=readUsers(),i=users.findIndex(u=>u.id===Number(id));if(i<0)throw new Error('Пользователь не найден.');const u=users[i];if(u.id===actor.id||u.role==='admin')throw new Error('Нельзя блокировать администратора.');if(u.is_active===enabled)throw new Error('Статус уже установлен.');users[i]={...u,is_active:enabled};localStorage.setItem(USERS,JSON.stringify(users));audit(actor,enabled?'user_unblock':'user_block','user',u.id,enabled?'Аккаунт разблокирован':'Аккаунт заблокирован');return publicUser(users[i]);};return globalThis.navigator?.locks?navigator.locks.request('roomsforyou.mock.users.write',write):write();}
// Возврат только на локальные страницы проекта, без внешних перенаправлений.
export function safeNext(raw){
    if(typeof raw!=='string'||! /^(?:booking|profile|booking-details|success|calendar|object|index|admin|admin-objects|admin-tariffs|admin-schedule|admin-bookings|admin-users|admin-log|admin-statistics)\.html(?:[?#][^\r\n]*)?$/.test(raw))return 'profile.html';
    return raw;
}
export function loginUrl(next='profile.html'){return 'login.html?'+new URLSearchParams({next:safeNext(next)});}
export function syncHeader(){
    const u=currentUser();
    document.querySelectorAll('header a[href="login.html"],header a[data-mock-account]').forEach(a=>{a.dataset.mockAccount='1';a.href=u?'profile.html':'login.html';a.textContent=u?'Личный кабинет':'Войти';});
}
if(typeof document!=='undefined'){
    const sync=()=>{try{syncHeader();}catch(e){console.error(e);}};
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',sync);else sync();
    window.addEventListener('pageshow',sync);
}
