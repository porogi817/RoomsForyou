// Локальный демонстрационный журнал: не является защищённым аудитом.
const KEY='roomsforyou.mock.audit.v1';
export function moscowNow(){const p=Object.fromEntries(new Intl.DateTimeFormat('en-CA',{timeZone:'Europe/Moscow',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'}).formatToParts(new Date()).map(x=>[x.type,x.value]));return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}:${p.second}`;}
export function readAudit(){return JSON.parse(localStorage.getItem(KEY)||'[]');}
export function audit(actor,action,entity,id,description){try{const rows=readAudit();rows.push({id:crypto.randomUUID(),user_id:actor?.id??null,user_name:actor?.full_name??null,action_type:action,entity_type:entity,entity_id:id??null,description,result:'success',created_at:moscowNow()});localStorage.setItem(KEY,JSON.stringify(rows));}catch(e){console.warn('Не удалось сохранить демонстрационный журнал',e);}}
