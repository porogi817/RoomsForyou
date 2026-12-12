import {API} from './api.js';
import {currentUser,safeNext} from './mock-auth.js';
const $=id=>document.getElementById(id),form=$('auth-form'),mode=form.dataset.mode;
const next=safeNext(new URLSearchParams(location.search).get('next'));
if(currentUser())location.replace(next);
$('switch-auth').href=(mode==='register'?'login.html':'register.html')+'?'+new URLSearchParams({next});
form.addEventListener('submit',async e=>{
    e.preventDefault();if(!form.reportValidity()||$('auth-submit').disabled)return;
    $('auth-error').hidden=true;$('auth-submit').disabled=true;
    try{
        const input={email:$('email').value,password:$('password').value};
        if(mode==='register'){
            if(input.password!==$('password-confirm').value)throw new Error('Пароли не совпадают.');
            await API.register({...input,full_name:$('fullname').value,phone:$('phone').value});
            location.replace('login.html?'+new URLSearchParams({next,registered:'1'}));
        }else{await API.login(input);location.replace(next);}
    }catch(error){$('auth-error').textContent=error.message;$('auth-error').hidden=false;$('auth-submit').disabled=false;}
});
if(mode==='login'&&new URLSearchParams(location.search).get('registered')==='1')$('auth-info').textContent='Регистрация успешна. Теперь войдите в аккаунт.';
