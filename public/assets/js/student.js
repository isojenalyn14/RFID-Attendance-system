function toggleMenu() {
    document.getElementById("sidebar").classList.toggle("open");
}

document.addEventListener("click", function(event) {

    const sidebar = document.getElementById("sidebar");
    const menuButton = document.querySelector(".menu-btn");

    if (
        sidebar &&
        menuButton &&
        !sidebar.contains(event.target) &&
        !menuButton.contains(event.target)
    ) {
        sidebar.classList.remove("open");
    }

});