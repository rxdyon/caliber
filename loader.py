# loader.py
import logging
import asyncio
from settings import Config
from core.bot import SupportBot

logging.basicConfig(
    level=Config.LOG_LEVEL,
    format='%(asctime)s - %(name)s - %(levelname)s - %(message)s'
)

async def main():
    if not Config.validate():
        logging.error("Configuration validation failed!")
        return
    
    bot = SupportBot(
        token=Config.BOT_TOKEN,
        admin_chat=Config.ADMIN_CHAT_ID
    )
    await bot.run()

if __name__ == "__main__":
    try:
        asyncio.run(main())
    except KeyboardInterrupt:
        logging.info("Bot stopped by user")
    except Exception as e:
        logging.error(f"Fatal error: {e}")