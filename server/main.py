"""Запускает только собственный loopback-сервис панели, не меняя старый сайт."""
import argparse
import threading
import time
from config import Config
from store import Store
from auth import Auth
from broker import Broker
from uploads import Uploads
from api import Api
from http_server import server


def maintain(store,broker):
    while True:
        time.sleep(60)
        try:
            store.tidy()
            with broker.lock:
                broker.results = {k:v for k,v in broker.results.items() if time.time()-v[0] < 600}
        except Exception:
            pass


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--port',type=int,default=18765)
    args = parser.parse_args()
    config = Config.environment()
    store = Store(config.state)
    auth,broker,uploads = Auth(store,config),Broker(store),Uploads(store,config)
    api = Api(store,auth,broker,uploads)
    store.tidy()
    threading.Thread(target=maintain,args=(store,broker),daemon=True).start()
    server(config,store,auth,broker,uploads,api,args.port).serve_forever(poll_interval=.5)


if __name__ == '__main__':
    main()
