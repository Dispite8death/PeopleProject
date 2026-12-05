// Ссылка хранит секрет во фрагменте: он не попадает в HTTP-запрос и Referer.
const validToken=token=>typeof token==='string'&&token.length===64&&/^[a-f0-9]+$/.test(token);

export function readAccessFragment(fragment){
 const params=new URLSearchParams(String(fragment||'').replace(/^#/,''));
 if(!params.has('access'))return {present:false,token:null};
 const tokens=params.getAll('access');
 const token=tokens.length===1&&Array.from(params).length===1&&validToken(tokens[0])?tokens[0]:null;
 return {present:true,token};
}

export function createAccessUrl(pageUrl,token){
 if(!validToken(token))throw new Error('Некорректная ссылка доступа.');
 const url=new URL(pageUrl);
 if(!['http:','https:'].includes(url.protocol))throw new Error('Некорректный адрес сайта.');
 url.username='';url.password='';url.search='';url.hash='access='+token;
 return url.href;
}

export function passwordError(password,confirmation){
 if(typeof password!=='string'||Array.from(password).length<12)return 'Пароль должен содержать не менее 12 символов.';
 if(new TextEncoder().encode(password).length>72)return 'Пароль слишком длинный. Используйте более короткую фразу.';
 if(password.includes('\0'))return 'Пароль содержит недопустимый символ.';
 if(password!==confirmation)return 'Пароли не совпадают. Проверьте повторный ввод.';
 return null;
}
