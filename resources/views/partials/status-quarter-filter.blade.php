<script>
(() => {
    const form = document.currentScript.closest('form');
    if (!form) return;
    const year = form.querySelector('[name="year"]');
    const quarter = form.querySelector('[name="quarter"]');
    if (!year || !quarter) return;
    quarter.title = 'ไตรมาสตามกิจกรรมล่าสุดของปีที่เลือก วันที่ก่อนปีอยู่ในกลุ่มก่อนปีงบ วันที่หลังปีหรือไม่มีหลักฐานอยู่ในกลุ่มหลังปีงบ / ไม่ระบุ';
    function refresh() {
        quarter.disabled = !year.value || year.value === 'all';
        if (quarter.disabled) quarter.value = '';
    }
    year.addEventListener('change', refresh);
    refresh();
})();
</script>
