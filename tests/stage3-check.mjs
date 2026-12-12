// Node.js 22+. Запускается из любого каталога, не изменяет браузер или БД.
import assert from 'node:assert/strict';
import {readFileSync, statSync} from 'node:fs';
import {resolve,dirname,relative} from 'node:path';
import {fileURLToPath} from 'node:url';
import {spawnSync} from 'node:child_process';
const root=fileURLToPath(new URL('../',import.meta.url));
const pages=['index','object','calendar','booking','success','login','register','profile','booking-details','admin','admin-objects','admin-tariffs','admin-schedule','admin-bookings','admin-users','admin-statistics','admin-log'].map(x=>x+'.html');
const modules=['api','catalog','object','calendar','booking','success','auth','profile','mock-auth','mock-store','mock-admin','mock-admin-extra','mock-audit','admin'].map(x=>'js/'+x+'.js');
const styles=['style','calendar','checkout-dynamic','account-dynamic','admin-dynamic'].map(x=>'css/'+x+'.css');
const fixtures=['objects','categories','tariffs','availability'].map(x=>'mock/'+x+'.json');
const suites=['mock-account','mock-admin','mock-admin-extra','mock-fixtures'].map(x=>'tests/'+x+'.mjs');
const missing=[];
function checkFile(path){try{if(!statSync(resolve(root,path)).isFile())missing.push(path);}catch{missing.push(path);}}
for(const f of [...pages,...modules,...styles,...fixtures,...suites,'tests/test-browser.mjs'])checkFile(f);
assert.equal(missing.length,0,'Отсутствуют файлы: '+missing.join(', '));
console.log('PASS: Все обязательные HTML, JS, CSS, JSON и тестовые файлы присутствуют');
const read=f=>readFileSync(resolve(root,f),'utf8').replace(/^\uFEFF/,'');
const links=[];
for(const page of pages){
    const source=read(page);
    for(const m of source.matchAll(/\b(?:src|href)\s*=\s*["']([^"']+)["']/gi)){
        const link=m[1].split(/[?#]/)[0];
        if(!link||/^(?:[a-z][a-z\d+.-]*:|\/\/)/i.test(link))continue;
        links.push(link.startsWith('/')?link.slice(1):relative(root,resolve(root,dirname(page),link)));
    }
}
for(const f of links)checkFile(f);
const rooms=JSON.parse(read('mock/objects.json')).data.objects;
for(const room of rooms)checkFile(room.image);
assert.equal(missing.length,0,'Отсутствуют локальные ресурсы: '+[...new Set(missing)].join(', '));
console.log('PASS: Локальные ссылки HTML и файлы фотографий существуют');
for(const f of modules){
    const res=spawnSync(process.execPath,['--check',resolve(root,f)],{stdio:'inherit'});
    if(res.status!==0)throw new Error('Синтаксис JavaScript: '+f);
    for(const m of read(f).matchAll(/(?:\bfrom\s*|\bimport\s*)["'](\.[^"']+)["']/g))checkFile(relative(root,resolve(root,dirname(f),m[1])));
}
assert.equal(missing.length,0,'Отсутствуют импортируемые модули: '+missing.join(', '));
console.log('PASS: Синтаксис и локальные импорты JavaScript');
for(const suite of suites){
    console.log('\n=== '+suite+' ===');
    const res=spawnSync(process.execPath,[resolve(root,suite)],{stdio:'inherit',timeout:60000});
    if(res.error)throw new Error('Ошибка запуска теста: '+suite+' — '+res.error.message);
    if(res.status!==0)throw new Error('Тест не пройден: '+suite);
}
console.log('\nSTAGE 3: ALL CHECKS PASSED');
