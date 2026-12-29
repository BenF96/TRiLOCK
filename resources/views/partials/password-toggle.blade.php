{{-- Show/hide button for the password input with id $for. Goes right after the input, inside a "relative" wrapper. --}}
<button type="button" onclick="const i=document.getElementById('{{ $for }}'); const show=i.type==='password'; i.type=show?'text':'password'; this.querySelector('i').className='fa-solid text-sm '+(show?'fa-eye-slash':'fa-eye');"
        class="absolute inset-y-0 right-0 flex items-center pr-4 text-slate-500 hover:text-cyan-400 transition cursor-pointer" tabindex="-1" aria-label="Show or hide password">
    <i class="fa-solid fa-eye text-sm"></i>
</button>
